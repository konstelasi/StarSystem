<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Access\SiteAccess;
use App\Api\ApiCaller;
use App\Models\ApiKey;
use App\Models\SchemaModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * Who a request to the API is, and what that caller may do.
 */
class ApiCallerTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    private const ACTIONS = [
        Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE, Ability::ENTRIES_TRASH, Ability::ENTRIES_RESTORE, Ability::ENTRIES_DELETE,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());

        Route::middleware('api')->get('api/test-caller', function (Request $request) {
            $caller = ApiCaller::of($request);

            return [
                'key' => $caller->key?->name,
                'sees' => SchemaModel::query()->pluck('id')->filter(fn (int $id) => $caller->sees($id))->values(),
                'header' => $request->headers->has('Authorization') || $request->server->has('HTTP_AUTHORIZATION'),
            ];
        });
    }

    /**
     * Makes the model public, straight in the settings.
     */
    private function publish(SchemaModel $model): void
    {
        $this->defaultSite()->update(['settings' => ['public_access' => ['models' => [['model_id' => $model->id, 'published_field' => null]]]]]);
    }

    /**
     * @param  array<int, list<string>>  $models
     */
    private function caller(array $models): ApiCaller
    {
        $key = $this->keys()->create(User::factory()->create(), 'App', [], $models)['key'];

        return ApiCaller::withKey(ApiKey::query()->findOrFail($key->id));
    }

    public function test_without_a_key_only_public_models_are_seen_and_nothing_is_written()
    {
        $posts = $this->model('posts');
        $orders = $this->model('orders');
        $this->publish($posts);

        $this->getJson('api/test-caller')->assertOk()->assertJson(['key' => null, 'sees' => [$posts->id]]);

        $caller = ApiCaller::withoutKey([$posts->id]);
        $this->assertTrue($caller->sees($posts->id));
        $this->assertFalse($caller->seesDrafts($posts->id));
        $this->assertFalse($caller->sees($orders->id));
        $this->assertTrue($caller->reaches($posts->id));
        $this->assertFalse($caller->reaches($orders->id));
        $this->assertFalse($caller->mayPublish($posts->id));
        $this->assertNull($caller->accountId());

        foreach (self::ACTIONS as $ability) {
            $this->assertFalse($caller->may($ability, $posts->id), $ability);
            $this->assertFalse($caller->mayOnEntry($ability, null, $posts->id), $ability);
        }

        foreach (array_keys(KeyAbility::files()) as $ability) {
            $this->assertFalse($caller->may($ability), $ability);
        }
    }

    public function test_a_key_is_recognised_and_its_secret_leaves_the_request()
    {
        $posts = $this->model('posts');
        $orders = $this->model('orders');
        $this->publish($posts);
        $token = $this->token(User::factory()->create(), models: [$orders->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED]]);

        // A key gets what it was given and not what the public sees on top.
        $this->withToken($token)->getJson('api/test-caller')
            ->assertOk()
            ->assertExactJson(['key' => 'Booking form', 'sees' => [$orders->id], 'header' => false]);
    }

    public function test_a_key_that_does_not_work_is_refused_and_not_read_as_no_key()
    {
        $this->withToken('ssk_wrong')->get('api/test-caller')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer')
            ->assertExactJson(['code' => 'key_invalid', 'message' => 'This API key is not valid for this site.', 'pointer' => '/header/Authorization', 'details' => []]);

        // A program whose key was never filled in.
        $this->withHeader('Authorization', 'Bearer ')->getJson('api/test-caller')->assertUnauthorized();
    }

    public function test_a_password_on_the_web_server_is_not_a_key()
    {
        $this->withBasicAuth('staging', 'secret')->getJson('api/test-caller')->assertOk()->assertJson(['key' => null]);
    }

    public function test_seeing_drafts_and_publishing_are_permissions_of_their_own()
    {
        $posts = $this->model('posts');

        $reader = $this->caller([$posts->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED]]);
        $this->assertTrue($reader->sees($posts->id));
        $this->assertFalse($reader->seesDrafts($posts->id));

        $all = $this->caller([$posts->id => [Ability::ENTRIES_VIEW]]);
        $this->assertTrue($all->sees($posts->id));
        $this->assertTrue($all->seesDrafts($posts->id));

        $form = $this->caller([$posts->id => [Ability::ENTRIES_CREATE]]);
        $this->assertTrue($form->may(Ability::ENTRIES_CREATE, $posts->id));
        $this->assertFalse($form->sees($posts->id));
        $this->assertFalse($form->mayPublish($posts->id));

        $this->assertTrue($this->caller([$posts->id => [Ability::ENTRIES_CREATE, Ability::ENTRIES_PUBLISH]])->mayPublish($posts->id));
    }

    public function test_an_own_entries_permission_covers_what_the_key_created_and_no_more()
    {
        $posts = $this->model('posts');
        $orders = $this->model('orders');
        $caller = $this->caller([$posts->id => [Ability::ENTRIES_UPDATE_OWN, Ability::ENTRIES_DELETE]]);
        $me = $caller->accountId();

        $this->assertTrue($caller->may(Ability::ENTRIES_UPDATE, $posts->id));
        $this->assertTrue($caller->mayOnEntry(Ability::ENTRIES_UPDATE, $me, $posts->id));
        $this->assertFalse($caller->mayOnEntry(Ability::ENTRIES_UPDATE, $me + 1, $posts->id));
        $this->assertFalse($caller->mayOnEntry(Ability::ENTRIES_UPDATE, null, $posts->id));
        $this->assertFalse($caller->mayOnEntry(Ability::ENTRIES_UPDATE, $me, $orders->id));
        $this->assertFalse($caller->mayOnEntry(Ability::ENTRIES_TRASH, $me, $posts->id));
        $this->assertTrue($caller->mayOnEntry(Ability::ENTRIES_DELETE, null, $posts->id));
    }

    public function test_code_that_asks_about_an_account_gets_the_keys_permissions()
    {
        $posts = $this->model('posts');
        $caller = $this->caller([$posts->id => [Ability::ENTRIES_VIEW]]);
        $access = app(SiteAccess::class);
        $account = $caller->account();

        $this->assertTrue($access->allows($account, Ability::ENTRIES_VIEW, $posts->id));
        $this->assertFalse($access->allows($account, Ability::ENTRIES_UPDATE, $posts->id));
        $this->assertFalse($access->isMember($account));

        $access->forget();
        $this->asSite($this->makeSite('other.test'));
        $this->assertFalse($access->allows($account, Ability::ENTRIES_VIEW, $posts->id));
    }
}
