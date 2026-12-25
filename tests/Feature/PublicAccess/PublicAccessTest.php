<?php

namespace Tests\Feature\PublicAccess;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\InvalidPublicAccess;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * One scenario, because a StarDust test costs set-up and a drain however
 * small.
 */
class PublicAccessTest extends TestCase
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

    public function test_a_model_is_private_until_it_is_made_public_in_a_way_that_can_hide_drafts()
    {
        $posts = $this->model('posts');
        $pages = $this->model('pages');
        $this->site->update(['settings' => ['two_factor_roles' => [3], 'frontend' => ['routes' => []]]]);

        $this->assertSame([], $this->access()->models());
        $this->assertNull($this->access()->forModel($posts));

        // Before the first tick the checkbox can't be filtered on, so drafts couldn't be left out.
        $switch = new PublicModel($posts->id, $this->field($posts, 'published'));
        $this->assertSame(['"Published" is still being indexed. Try again in a minute, once the background work has run.'], $this->access()->problems($switch));

        $this->drain();
        $this->assertSame([], $this->access()->problems($switch));

        $problem = fn (int $model, ?string $field = null) => $this->access()->problems(new PublicModel($model, $field))[0] ?? null;
        $this->assertSame("This model doesn't exist or is being deleted.", $problem(0));
        $this->assertSame("This model doesn't exist or is being deleted.", $problem(999999));
        $this->assertSame("The field that marks an entry as published wasn't found. Pick another, or none.", $problem($posts->id, (string) Str::uuid()));
        $this->assertSame("The field that marks an entry as published wasn't found. Pick another, or none.", $problem($posts->id, $this->field($pages, 'published')));
        $this->assertSame('"Title" isn\'t a checkbox. Pick a checkbox field, or none.', $problem($posts->id, $this->field($posts, 'title')));
        $this->assertSame('Make "Featured" filterable in the builder so unpublished entries can be left out.', $problem($posts->id, $this->field($posts, 'featured')));
        $this->assertSame('"Agreed" is required, so it is ticked on every entry and there could be no drafts. Pick another, or none.', $problem($posts->id, $this->field($posts, 'agreed')));
        $this->assertNull($problem($posts->id));

        // Each model is saved on its own and the rest of the settings stay.
        $this->access()->put($switch);
        $this->access()->put(new PublicModel($pages->id, null));
        $this->assertEquals([$switch, new PublicModel($pages->id, null)], $this->access()->models());
        $this->assertEquals($switch, $this->access()->forModel($posts));
        $this->assertEquals(new PublicModel($pages->id, null), $this->access()->forModel($pages->id));
        $this->assertSame([3], $this->site->refresh()->settings['two_factor_roles']);
        $this->assertSame([], $this->site->settings['frontend']['routes']);

        // Saving a model again replaces its row, and a refused one changes nothing.
        $this->access()->put(new PublicModel($pages->id, $this->field($pages, 'published')));
        $this->assertSame($this->field($pages, 'published'), $this->access()->forModel($pages)?->publishedField);

        try {
            $this->access()->put(new PublicModel($posts->id, $this->field($posts, 'title')));
            $this->fail('It should have been refused.');
        } catch (InvalidPublicAccess $e) {
            $this->assertCount(1, $e->problems);
        }

        $this->assertEquals($switch, $this->access()->forModel($posts));

        // Another site can neither see nor open this site's models.
        $this->asSite($this->makeSite(Str::lower(Str::random(12)).'.test'));
        $this->assertSame([], $this->access()->models());
        $this->assertSame("This model doesn't exist or is being deleted.", $problem($posts->id));
        $this->asSite($this->site);

        // A switch that is no longer a checkbox, however that came to be, makes the model private.
        SchemaField::query()->where('id', $this->field($posts, 'published'))->update(['type' => 'text']);
        $this->assertNull($this->access()->forModel($posts));
        $this->assertSame([$posts->id => '"Published" isn\'t a checkbox. Pick a checkbox field, or none.'], $this->access()->lost());
        SchemaField::query()->where('id', $this->field($posts, 'published'))->update(['type' => 'checkbox']);
        $this->assertSame([], $this->access()->lost());
        $this->assertNotNull($this->access()->forModel($posts));

        // A model whose switch is gone is private again, since its drafts could no longer be told apart.
        SchemaField::query()->where('id', $this->field($posts, 'published'))->delete();
        $this->assertNull($this->access()->forModel($posts));
        $this->assertCount(1, $this->access()->models());

        // So is one that is being deleted, or that someone made private.
        $pages->update(['status' => SchemaModel::DELETING]);
        $this->assertSame([], $this->access()->models());
        $pages->update(['status' => SchemaModel::ACTIVE]);
        $this->assertCount(1, $this->access()->models());
        $this->access()->forget($pages->id);
        $this->assertSame([], $this->access()->models());
    }

    private function access(): PublicAccess
    {
        return $this->app->make(PublicAccess::class);
    }

    private function field(SchemaModel $model, string $key): string
    {
        return SchemaField::query()->where('model_id', $model->id)->where('key', $key)->firstOrFail()->id;
    }

    private function model(string $slug): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'featured', 'Featured', 'checkbox'),
            new FieldSpec((string) Str::uuid(), 'agreed', 'Agreed', 'checkbox', required: true),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }
}
