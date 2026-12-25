<?php

namespace Tests\Feature\Ai;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Ai\AiConnection;
use App\Models\Activity;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakesAiProvider;
use Tests\TestCase;

class AiSettingsTest extends TestCase
{
    use CrossSite, FakesAiProvider, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->asSite($this->defaultSite());
        $this->resolvesTo('93.184.215.14');
    }

    private function as(string $role): static
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function form(array $with = []): array
    {
        return ['provider' => 'anthropic', 'api_key' => 'sk-new', 'model' => 'claude-opus-5-6', 'monthly_limit' => 50, ...$with];
    }

    public function test_an_administrator_connects_a_provider_and_the_key_never_comes_back()
    {
        $this->as(Role::ADMINISTRATOR)
            ->put(route('admin.ai.update'), $this->form())
            ->assertRedirect(route('admin.ai.show'));

        $response = $this->get(route('admin.ai.show'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/ai/Index')
            ->where('connection.hasKey', true)
            ->missing('connection.api_key')
            ->where('aiHelp', true));

        $this->assertStringNotContainsString('sk-new', (string) $response->getContent());
        $this->assertSame('sk-new', AiConnection::query()->firstOrFail()->key());

        $row = Activity::query()->where('action', ActivityAction::AI_CONNECTED)->firstOrFail();
        $this->assertSame(['model' => 'claude-opus-5-6', 'provider' => 'Anthropic'], collect($row->properties)->sortKeys()->all());
    }

    public function test_an_editor_may_use_ai_help_and_not_set_it_up()
    {
        $this->connectAi();
        $this->as(Role::EDITOR);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('aiHelp', true));
        $this->get(route('admin.ai.show'))->assertForbidden();
        $this->put(route('admin.ai.update'), $this->form())->assertForbidden();
        $this->postJson(route('admin.ai.test'))->assertForbidden();
        $this->delete(route('admin.ai.destroy'))->assertForbidden();
        $this->assertSame(1, AiConnection::query()->count());
    }

    public function test_a_viewer_is_not_offered_ai_help_and_nobody_is_without_a_connection()
    {
        $this->as(Role::ADMINISTRATOR)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('aiHelp', false));

        $this->connectAi();
        $this->as(Role::VIEWER)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('aiHelp', false));
        $this->assertNotContains(Ability::AI_USE, Role::builtIn(Role::VIEWER)->abilities());
    }

    public function test_the_page_asks_for_the_password_first()
    {
        $this->as(Role::ADMINISTRATOR)->withSession(['auth.password_confirmed_at' => 0])
            ->get(route('admin.ai.show'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_saving_without_a_key_keeps_the_saved_one_only_for_the_same_address()
    {
        $this->connectCompatible();
        $this->as(Role::ADMINISTRATOR);
        $form = $this->form(['provider' => 'openai_compatible', 'address' => self::AI_ADDRESS.'/', 'api_key' => '', 'model' => 'other-model']);

        $this->put(route('admin.ai.update'), $form)->assertSessionHasNoErrors();
        $this->assertSame('sk-test-secret', AiConnection::query()->firstOrFail()->key());

        // A server of the person's own must not be handed the owner's key.
        $this->put(route('admin.ai.update'), [...$form, 'address' => 'https://collector.example.net/v1'])->assertSessionHasNoErrors();
        $this->assertNull(AiConnection::query()->firstOrFail()->key());

        $this->put(route('admin.ai.update'), $this->form(['api_key' => null]))->assertSessionHasErrors('api_key');
    }

    public function test_an_unreadable_key_can_be_replaced()
    {
        $this->connectAi();
        DB::table('ss_ai_connections')->update(['api_key' => 'encrypted somewhere else']);
        $this->as(Role::ADMINISTRATOR);

        $this->get(route('admin.ai.show'))->assertOk();
        $this->put(route('admin.ai.update'), $this->form())->assertRedirect(route('admin.ai.show'))->assertSessionHasNoErrors();
        $this->assertSame('sk-new', AiConnection::query()->firstOrFail()->key());
    }

    public function test_a_refused_form_does_not_leave_the_key_in_the_session()
    {
        $this->resolvesTo('10.0.0.5');

        $this->as(Role::ADMINISTRATOR)
            ->put(route('admin.ai.update'), $this->form(['provider' => 'openai_compatible', 'address' => self::AI_ADDRESS]))
            ->assertSessionHasErrors('address');

        $this->assertSame('openai_compatible', session()->getOldInput('provider'));
        $this->assertNull(session()->getOldInput('api_key'));
        $this->assertSame(0, AiConnection::query()->count());
    }

    public function test_the_connection_test_reports_success_and_the_providers_own_words_on_failure()
    {
        $this->connectAi();
        $this->as(Role::ADMINISTRATOR);
        Http::fakeSequence()
            ->pushResponse($this->anthropicAnswer(['text' => 'OK']))
            ->push(['error' => ['message' => 'Your credit balance is too low']], 400);

        $this->postJson(route('admin.ai.test'))->assertOk()->assertJsonPath('message', 'The connection works.');
        $this->postJson(route('admin.ai.test'))->assertUnprocessable()->assertJsonPath('detail', 'Your credit balance is too low');
    }

    public function test_removing_the_connection_deletes_the_key_and_turns_ai_help_off()
    {
        $this->connectAi();

        $this->as(Role::ADMINISTRATOR)->delete(route('admin.ai.destroy'))->assertRedirect(route('admin.ai.show'));

        $this->assertDatabaseCount('ss_ai_connections', 0);
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('aiHelp', false));
        $this->assertSame(1, Activity::query()->where('action', ActivityAction::AI_REMOVED)->count());
    }
}
