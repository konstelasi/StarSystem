<?php

namespace Tests\Feature\Access;

use App\Access\Ability;
use App\Models\Role;
use App\Models\SchemaModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

/**
 * Publishing became an ability of its own, and nobody who wrote entries
 * before may lose it.
 */
class PublishGrantTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    /**
     * @param  list<string>  $abilities
     * @param  array<int, list<string>>  $models
     */
    private function role(array $abilities, array $models = []): Role
    {
        $role = Role::create(['tenant_id' => 1, 'name' => Str::random(12)]);
        $role->syncAbilities($abilities);
        $role->syncModelAbilities($models);

        return $role;
    }

    public function test_every_role_that_writes_may_publish_with_the_same_limits()
    {
        $this->asSite($this->defaultSite());
        $posts = SchemaModel::create(['stardust_model_id' => 9801, 'slug' => 'posts', 'label' => 'Posts']);
        $migration = require database_path('migrations/2026_12_25_120000_grant_publishing_to_roles_that_write_entries.php');
        $writer = $this->role([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE_OWN]);
        $poster = $this->role([Ability::ENTRIES_VIEW], [$posts->id => [Ability::ENTRIES_CREATE]]);
        $reader = $this->role([Ability::ENTRIES_VIEW, Ability::ENTRIES_TRASH]);
        DB::table('ss_role_abilities')->where('ability', 'entries.publish')->delete();

        $migration->up();

        $this->assertContains(Ability::ENTRIES_PUBLISH, Role::builtIn(Role::EDITOR)->abilities());
        $this->assertNotContains(Ability::ENTRIES_PUBLISH, Role::builtIn(Role::VIEWER)->abilities());
        $this->assertContains(Ability::ENTRIES_PUBLISH, $writer->abilities());
        $this->assertNotContains(Ability::ENTRIES_PUBLISH, $poster->abilities());
        $this->assertEqualsCanonicalizing([Ability::ENTRIES_CREATE, Ability::ENTRIES_PUBLISH], $poster->modelAbilities()[$posts->id]);
        $this->assertNotContains(Ability::ENTRIES_PUBLISH, $reader->abilities());

        $migration->down();
        $this->assertEqualsCanonicalizing([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE_OWN], $writer->abilities());
    }
}
