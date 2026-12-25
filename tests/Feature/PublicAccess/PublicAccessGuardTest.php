<?php

namespace Tests\Feature\PublicAccess;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccessGuard;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\ModelToCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

/**
 * Nothing here asks StarDust, so the models are rows and nothing more.
 */
class PublicAccessGuardTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    public function test_the_builder_keeps_the_published_switch_of_a_public_model_and_the_model_itself()
    {
        $this->asSite($this->defaultSite());

        $posts = SchemaModel::create(['stardust_model_id' => 1, 'slug' => 'posts', 'label' => 'Posts']);
        $switch = $this->addField($posts, 'published', 'Published', 'checkbox', filterable: true);
        $title = $this->addField($posts, 'title', 'Title', 'text');
        $guard = $this->app->make(PublicAccessGuard::class);

        $change = fn (string $uuid, array $with) => array_map(fn (FieldSpec $field) => $field->uuid === $uuid ? $field->with($with) : $field, ModelSchema::fromModel($posts)->fields);
        $errors = fn (array $fields) => $guard->errors(new ModelToCheck($posts, ModelSchema::fromModel($posts)->withFields($fields)));

        // A private model can be changed freely.
        $this->assertSame([], $errors([]));
        $this->assertNull($guard->deleteProblem($posts));

        $this->makePublic(new PublicModel($posts->id, $switch));

        $only = fn (string $message) => [['field_uuid' => $switch, 'message' => '"Published" publishes the entries of this model, so '.$message.' Choose another published box, or none, under Public access first.']];
        $this->assertSame($only("it can't be removed."), $errors([]));
        $this->assertSame($only("its type can't change."), $errors($change($switch, ['type' => 'text'])));
        $this->assertSame($only('it must stay filterable.'), $errors($change($switch, ['filterable' => false])));
        $this->assertSame($only("it can't become required."), $errors($change($switch, ['required' => true])));
        $this->assertSame([], $errors($change($switch, ['label' => 'Live', 'key' => 'live'])));
        $this->assertSame([], $errors($change($title, ['type' => 'textarea'])));
        $this->assertSame([], $guard->errors(new ModelToCheck(null, new ModelSchema('news', 'News'))));
        $this->assertNotNull($guard->deleteProblem($posts));

        // Without a switch nothing about its fields matters, and it still can't be deleted.
        $this->makePublic(new PublicModel($posts->id, null));
        $this->assertSame([], $errors([]));
        $this->assertNotNull($guard->deleteProblem($posts));
    }

    private function makePublic(PublicModel $model): void
    {
        $this->defaultSite()->update(['settings' => ['public_access' => ['models' => [$model->toArray()]]]]);
        $this->asSite($this->defaultSite());
    }

    private function addField(SchemaModel $model, string $key, string $label, string $type, bool $filterable = false): string
    {
        return SchemaField::create([
            'id' => (string) Str::uuid(), 'model_id' => $model->id, 'key' => $key, 'label' => $label, 'type' => $type,
            'filterable' => $filterable, 'position' => 0,
        ])->id;
    }
}
