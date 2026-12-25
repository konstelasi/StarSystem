<?php

namespace Tests\Feature\Import;

use App\Access\AbilityRegistry;
use App\Import\WordPress\Importer;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class ImportPublishingTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    public function test_publishing_needs_its_ability_wherever_there_is_one()
    {
        $this->asSite($this->defaultSite());
        $model = SchemaModel::create(['stardust_model_id' => 987654, 'slug' => 'posts', 'label' => 'Posts']);
        $person = User::factory()->create();
        SiteUser::query()->where('user_id', $person->id)->update(['role_id' => Role::builtIn(Role::VIEWER)->id]);
        $owner = User::factory()->installOwner()->create();
        $exists = false;

        $registry = $this->partialMock(AbilityRegistry::class);
        $registry->shouldReceive('exists')->andReturnUsing(function () use (&$exists) {
            return $exists;
        });
        $importer = app(Importer::class);

        $this->assertTrue($importer->mayPublish($person->id, $model));

        $exists = true;
        $this->assertFalse($importer->mayPublish($person->id, $model));
        $this->assertFalse($importer->mayPublish(null, $model));
        $this->assertTrue($importer->mayPublish($owner->id, $model));
    }
}
