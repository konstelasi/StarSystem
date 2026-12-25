<?php

namespace Tests\Feature\Admin;

use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * One scenario, because a StarDust test costs set-up and a drain however
 * small. Requests go through the test site's own domain.
 */
class PublicAccessControllerTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust;

    /**
     * StarDust commits on its own connection, so the promotions a test
     * queues outlive its rollback. Finishing them keeps later ticks idle.
     */
    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_models_are_opened_and_closed_one_at_a_time_by_who_may()
    {
        config(['starsystem.multisite' => true]);

        $posts = $this->model('posts');
        $orders = $this->model('orders');
        $this->drain();
        $box = $this->field($posts, 'published');

        // Guests and roles without the ability get nowhere.
        $this->get($this->url('index'))->assertRedirect();

        foreach ([Role::EDITOR, Role::VIEWER] as $role) {
            $this->actingAs($this->memberAs(Role::builtIn($role)));
            $this->get($this->url('index'))->assertForbidden();
            $this->put($this->url('update', $posts), ['published_field' => null])->assertForbidden();
            $this->delete($this->url('destroy', $posts))->assertForbidden();
        }

        // The page names what opening a model gives away, and which checkboxes can hold drafts back.
        $this->actingAs($this->memberAs(Role::builtIn(Role::ADMINISTRATOR)));
        $this->get($this->url('index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/public-access/Index')
            ->has('models', 2)
            ->where('models.0.label', 'Orders')
            ->where('models.1.label', 'Posts')
            ->where('models.1.public', false)
            ->where('models.1.problem', null)
            ->where('models.1.fields', ['Title', 'Published', 'Featured'])
            ->where('models.1.checkboxes.0', ['uuid' => $box, 'label' => 'Published', 'problem' => null])
            ->where('models.1.checkboxes.1.problem', 'Make "Featured" filterable in the builder so unpublished entries can be left out.')
            ->where('models.1.may_open', true)
            ->where('editable', true));

        // A box that can't be used is refused, and so is a request that names none by leaving it out.
        $this->put($this->url('update', $posts), ['published_field' => $this->field($posts, 'featured')])->assertSessionHasErrors('published_field');
        $this->put($this->url('update', $posts), [])->assertSessionHasErrors('published_field');
        $this->assertSame([], $this->public()->models());

        $this->put($this->url('update', $posts), ['published_field' => $box])->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', 'Posts is public.');
        $this->assertSame($box, $this->public()->forModel($posts)?->publishedField);
        $this->assertNull($this->public()->forModel($orders));
        $this->assertLogged(ActivityAction::MODEL_MADE_PUBLIC, 'Posts', ['published_box' => 'Published']);

        $this->put($this->url('update', $posts), ['published_field' => null])->assertSessionHasNoErrors();
        $this->assertNull($this->public()->forModel($posts)?->publishedField);
        $this->assertLogged(ActivityAction::PUBLISHED_BOX_CHANGED, 'Posts', ['published_box' => null]);

        // Saving what is already there logs nothing more.
        $this->put($this->url('update', $posts), ['published_field' => null])->assertSessionHasNoErrors();
        $this->assertSame(1, Activity::query()->where('action', ActivityAction::PUBLISHED_BOX_CHANGED)->count());

        // Someone who can't publish a model's entries can't open them to everyone, but can always close it.
        $keeper = Role::create(['tenant_id' => $this->site->id, 'name' => 'Keeper']);
        $keeper->syncAbilities(['public_access.view', 'public_access.update', 'entries.view']);
        $this->actingAs($this->memberAs($keeper));
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->where('models.0.may_open', false));
        $this->put($this->url('update', $orders), ['published_field' => null])->assertSessionHasErrors(['published_field' => 'You need to be able to view and publish entries of Orders to make it public.']);
        $this->put($this->url('update', $posts), ['published_field' => $box])->assertSessionHasErrors('published_field');
        $this->assertNull($this->public()->forModel($orders));
        $this->delete($this->url('destroy', $posts))->assertInertiaFlash('toast.message', 'Posts is private.');
        $this->assertSame([], $this->public()->models());
        $this->assertLogged(ActivityAction::MODEL_MADE_PRIVATE, 'Posts', null);

        // A model that lost its box is private, and the page says why.
        $this->actingAs($this->memberAs(Role::builtIn(Role::ADMINISTRATOR)));
        $this->put($this->url('update', $posts), ['published_field' => $box])->assertSessionHasNoErrors();
        SchemaField::query()->whereKey($box)->delete();
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->where('models.1.public', false)
            ->where('models.1.problem', "The field that marks an entry as published wasn't found. Pick another, or none."));

        // Another site sees none of it, and can't open this site's models.
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $this->actingAs(User::factory()->installOwner()->create());
        $this->get($this->url('index', site: $other))->assertOk()->assertInertia(fn (Assert $page) => $page->where('models', []));
        $this->put($this->url('update', $orders, $other), ['published_field' => null])->assertNotFound();
    }

    /**
     * @param  array<string, mixed>|null  $with
     */
    private function assertLogged(string $action, string $model, ?array $with): void
    {
        $row = Activity::query()->latest('id')->firstOrFail();

        $this->assertSame($action, $row->action);
        $this->assertSame($model, $row->subject_label);
        $this->assertSame($with, $row->properties);
    }

    /**
     * Read from the database, since a request works on its own copy of the site.
     */
    private function public(): PublicAccess
    {
        $this->asSite($this->site->refresh());

        return $this->app->make(PublicAccess::class);
    }

    private function memberAs(Role $role): User
    {
        $this->asSite($this->site);
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    private function field(SchemaModel $model, string $key): string
    {
        return SchemaField::query()->where('model_id', $model->id)->where('key', $key)->firstOrFail()->id;
    }

    private function url(string $action, ?SchemaModel $model = null, ?Site $site = null): string
    {
        return 'http://'.($site ?? $this->site)->domains[0].route("admin.public-access.{$action}", $model === null ? [] : ['model' => $model->id], absolute: false);
    }

    private function model(string $slug): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'featured', 'Featured', 'checkbox'),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }
}
