<?php

namespace Tests\Feature\Activity;

use App\Activity\ActivityAction;
use App\Activity\ActivityDescriber;
use App\Models\Activity;
use App\Schema\ModelSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrossSite;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

class ModelActivityTest extends TestCase
{
    use CrossSite, ManagesTestModels, RefreshDatabase, UsesStarDust;

    public function test_creating_changing_and_deleting_a_model_are_each_logged()
    {
        $model = $this->create('articles', 'Articles');

        $desired = ModelSchema::fromModel($model->refresh())->withLabel('News');
        $this->assertTrue($this->manager()->save($model, $desired)->succeeded());

        // Saving what is already there is not a change.
        $this->manager()->save($model, ModelSchema::fromModel($model->refresh()));

        $this->manager()->deleteModel($model);

        $rows = Activity::query()->orderBy('id')->get();

        $this->assertSame(
            [ActivityAction::MODEL_CREATED, ActivityAction::MODEL_UPDATED, ActivityAction::MODEL_DELETED],
            $rows->pluck('action')->all(),
        );
        $this->assertSame(['Articles', 'News', 'News'], $rows->pluck('subject_label')->all());
        $this->assertSame('model', $rows[0]->subject_type);
        $this->assertNotEmpty(ActivityDescriber::details($rows[0]));
    }
}
