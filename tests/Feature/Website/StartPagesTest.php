<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakesAiProvider;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The pages AI help proposes and writes once the starter site is made, saved
 * one at a time by the person.
 */
class StartPagesTest extends TestCase
{
    use CrossSite, FakesAiProvider, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private const ABOUT = 'We are a bakery in Bandung, open from 8 to 5. We bake sourdough for families.';

    private User $owner;

    private int $roles = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_a_description_becomes_a_list_of_pages_and_nothing_is_saved()
    {
        $this->starter();
        $pages = $this->model();
        $this->connectAi();
        $this->answer(['pages' => [
            $this->planned('home', 'Home'),
            $this->planned('about', 'About us', "Who bakes,\n  and since 1998."),
            $this->planned('contact', 'Contact'),
            $this->planned('new', ''),
            $this->planned('new', 'about US'),
            'a page',
            $this->planned('about', 'Our story'),
            $this->planned('new', 'Bread'),
            $this->planned('new', 'Cakes'),
            $this->planned('new', str_repeat('a', 70)),
            $this->planned('new', 'Seventh'),
        ]], ['pages' => []]);

        $listed = $this->plan()->assertOk()->json('pages');

        $this->assertSame(['About us', 'Contact', 'Our story', 'Bread', 'Cakes', 'Home'], array_column($listed, 'title'));
        $this->assertSame(['about', 'contact', 'new', 'new', 'new', 'home'], array_column($listed, 'kind'));
        $this->assertSame([true, true, false, false, false, true], array_column($listed, 'fills'));
        $this->assertSame('Who bakes, and since [Add a number].', $listed[0]['purpose']);
        $this->assertCount(3, app(EntryManager::class)->page($pages, null)->rows);

        $this->plan()->assertUnprocessable()
            ->assertExactJson(['message' => 'The answer held no page to propose. Try again with a few more words.']);
    }

    public function test_it_needs_ai_help_and_the_right_to_set_up_the_site()
    {
        $this->starter();
        $this->connectAi();
        Http::fake();

        $this->plan('')->assertJsonValidationErrors('about');
        $this->plan(str_repeat('a', 1501))->assertJsonValidationErrors('about');

        // Everything the starter takes, but no AI help, and then the other way round.
        $this->actingAs($this->account(['frontend.update', 'models.create', 'public_access.update', 'entries.create', 'entries.publish']));
        $this->plan()->assertForbidden();
        $this->actingAs($this->account(['frontend.update', 'entries.create', 'ai.use']));
        $this->plan()->assertForbidden();

        Http::assertNothingSent();

        // The part goes with the box.
        $this->actingAs($this->owner)->delete($this->address('/admin/pages/frontend/start'))->assertRedirect();
        $this->plan()->assertNotFound();
    }

    /**
     * A site with the starter's pages, and its owner signed in.
     */
    private function starter(): void
    {
        config(['starsystem.multisite' => true]);
        $this->actingAs($this->owner = User::factory()->installOwner()->create());

        for ($round = 0; $round < 8 && ($this->site->refresh()->settings['frontend']['start']['state'] ?? 'working') === 'working'; $round++) {
            $this->post($this->address('/admin/pages/frontend/start'))->assertSessionHasNoErrors();
            $this->drain();
        }

        $this->assertSame('done', $this->site->refresh()->settings['frontend']['start']['state']);
    }

    private function model(): SchemaModel
    {
        return SchemaModel::query()->where('slug', 'pages')->firstOrFail();
    }

    /**
     * @param  list<string>  $abilities
     */
    private function account(array $abilities): User
    {
        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Role '.++$this->roles]);
        $role->syncAbilities($abilities);
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    /**
     * What the provider answers, in the order it is asked.
     *
     * @param  array<string, mixed>  ...$answers
     */
    private function answer(array ...$answers): void
    {
        $sequence = Http::sequence();

        foreach ($answers as $answer) {
            $sequence->pushResponse($this->anthropicAnswer($answer));
        }

        Http::fake(['*' => $sequence]);
    }

    /**
     * @return array{kind: string, title: string, purpose: string}
     */
    private function planned(string $kind, string $title, string $purpose = 'Says something.'): array
    {
        return ['kind' => $kind, 'title' => $title, 'purpose' => $purpose];
    }

    private function plan(string $about = self::ABOUT): TestResponse
    {
        return $this->postJson($this->address('/admin/pages/frontend/start/plan'), ['about' => $about]);
    }

    private function address(string $path): string
    {
        return 'http://'.$this->site->domains[0].($path === '/' ? '' : $path);
    }
}
