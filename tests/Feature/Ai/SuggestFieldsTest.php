<?php

namespace Tests\Feature\Ai;

use App\Access\SiteAccess;
use App\Ai\AiConnection;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakesAiProvider;
use Tests\TestCase;

class SuggestFieldsTest extends TestCase
{
    use CrossSite, FakesAiProvider, RefreshDatabase;

    private SchemaModel $model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        $this->model = SchemaModel::create(['stardust_model_id' => 987654, 'slug' => 'dishes', 'label' => 'Dishes']);
        $this->as(Role::ADMINISTRATOR);
    }

    private function as(string $role): static
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $this->actingAs($user);
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function field(string $label, string $type, array $with = []): array
    {
        return ['label' => $label, 'key' => '', 'type' => $type, 'helper' => '', 'required' => false, 'filterable' => false,
            'shown_in_list' => false, 'options' => [], 'settings' => [], ...$with];
    }

    /**
     * @param  list<mixed>  $fields
     * @param  list<string>  $uncovered
     */
    private function answered(array $fields, array $uncovered = []): TestResponse
    {
        $this->connectAi();
        Http::fake(['*' => $this->anthropicAnswer(['fields' => $fields, 'uncovered' => $uncovered])]);

        return $this->ask();
    }

    private function ask(): TestResponse
    {
        return $this->postJson(route('admin.ai.help.fields', $this->model->id), [
            'description' => 'a menu with dishes, prices and photos',
            'existing' => ['Course'],
        ]);
    }

    public function test_a_description_becomes_fields_the_builder_can_load_and_nothing_is_saved()
    {
        $response = $this->answered([
            $this->field('Dish name', 'text', ['key' => 'dish_name', 'required' => true, 'shown_in_list' => true, 'settings' => [['name' => 'max_length', 'value' => '80']]]),
            $this->field('Price', 'number', ['key' => 'price', 'filterable' => true]),
            $this->field('Photos', 'file', ['key' => 'photos', 'settings' => [['name' => 'multiple', 'value' => 'true'], ['name' => 'accept', 'value' => 'image/*, .pdf']]]),
        ], ['A link to the chef who made it.'])->assertOk();

        $response->assertJsonPath('fields.0.key', 'dish_name')
            ->assertJsonPath('fields.0.required', true)
            ->assertJsonPath('fields.0.settings.max_length', 80)
            ->assertJsonPath('fields.1.filterable', true)
            ->assertJsonPath('fields.2.settings.multiple', true)
            ->assertJsonPath('fields.2.settings.accept', ['image/*', '.pdf'])
            ->assertJsonPath('notes', [])
            ->assertJsonPath('uncovered', ['A link to the chef who made it.']);
        $this->assertSame(0, SchemaField::query()->count());

        $sent = json_decode($this->sentToAi()['messages'][0]['content'][0]['text'], true);
        $this->assertSame(['model' => 'Dishes', 'existing_fields' => ['Course'], 'request' => 'a menu with dishes, prices and photos'], $sent);
    }

    public function test_what_does_not_fit_this_install_is_left_out_with_a_note()
    {
        $response = $this->answered([
            $this->field('Chef', 'relation'),
            $this->field('Map', 'hologram'),
            $this->field('', 'text'),
            'not a field',
            $this->field('Name', 'text', ['key' => 'Bad Key!', 'settings' => [['name' => 'max_length', 'value' => '-3'], ['name' => 'invented', 'value' => 'x']]]),
            $this->field('Name', 'textarea', ['filterable' => true]),
        ])->assertOk();

        $response->assertJsonCount(2, 'fields')
            ->assertJsonPath('fields.0.key', 'name')
            ->assertJsonPath('fields.0.settings.max_length', null)
            ->assertJsonMissingPath('fields.0.settings.invented')
            ->assertJsonPath('fields.1.key', 'name_2')
            ->assertJsonPath('fields.1.filterable', false);

        $notes = implode("\n", $response->json('notes'));
        $this->assertStringContainsString('"Chef" was left out', $notes);
        $this->assertStringContainsString('"Map" was left out', $notes);
        $this->assertStringContainsString('without a name', $notes);
        $this->assertStringContainsString('"Maximum length" of "Name"', $notes);
    }

    public function test_choices_become_options_and_an_empty_list_is_pointed_out()
    {
        $response = $this->answered([
            $this->field('Course', 'select', ['options' => ['Main course', 'Dessert', 'Dessert', '']]),
            $this->field('Size', 'radio'),
        ])->assertOk();

        $this->assertSame(
            [['value' => 'main_course', 'label' => 'Main course'], ['value' => 'dessert', 'label' => 'Dessert']],
            $response->json('fields.0.settings.options.options'),
        );
        $this->assertStringContainsString('"Size" has no options yet', implode("\n", $response->json('notes')));
    }

    public function test_an_answer_without_a_usable_field_says_so()
    {
        $this->answered([$this->field('Map', 'hologram')])->assertUnprocessable()->assertJsonPath('message', fn (string $message) => str_contains($message, 'No usable field'));
    }

    public function test_a_refusal_a_broken_answer_and_a_timeout_give_a_plain_message()
    {
        $this->connectAi();
        Http::fakeSequence()
            ->pushResponse($this->anthropicAnswer('', 'refusal'))
            ->pushResponse($this->anthropicAnswer('{"fields": [{"label"'))
            ->pushResponse($this->anthropicAnswer(['fields' => 'none', 'uncovered' => null]));

        foreach (range(1, 3) as $_) {
            $this->assertNotSame('', $this->ask()->assertUnprocessable()->json('message'));
        }
    }

    public function test_a_timeout_gives_a_plain_message()
    {
        $this->connectAi();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->assertStringNotContainsString('cURL', $this->ask()->assertUnprocessable()->json('message'));
    }

    public function test_only_someone_who_may_change_this_model_can_ask()
    {
        $this->connectAi();
        Http::fake();

        // An Editor may use AI help but not change a model.
        $this->as(Role::EDITOR)->ask()->assertForbidden();

        $other = $this->makeSite('other.example.com');
        $this->asSite($other);
        $theirs = SchemaModel::create(['stardust_model_id' => 987655, 'slug' => 'theirs', 'label' => 'Theirs']);
        $this->asSite($this->defaultSite());

        $this->as(Role::ADMINISTRATOR)
            ->postJson(route('admin.ai.help.fields', $theirs->id), ['description' => 'a menu', 'existing' => []])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_nothing_is_offered_without_a_connection()
    {
        Http::fake();

        $this->ask()->assertUnprocessable()->assertJsonPath('message', 'AI help isn\'t set up for this site.');
        Http::assertNothingSent();
        $this->assertSame(0, AiConnection::query()->count());
    }
}
