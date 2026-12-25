<?php

namespace Tests\Feature\PublicAccess;

use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GrantPublicAccessMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_role_that_could_publish_a_model_keeps_that()
    {
        $watcher = Role::create(['tenant_id' => 1, 'name' => 'Watcher']);
        $watcher->syncAbilities(['site.view']);
        $designer = Role::create(['tenant_id' => 1, 'name' => 'Designer']);
        $designer->syncAbilities(['site.view', 'site.update']);

        $grant = require database_path('migrations/2026_12_25_110003_grant_public_access_abilities_to_roles.php');
        $grant->up();

        $this->assertEqualsCanonicalizing(['public_access.view', 'site.view'], $watcher->abilities());
        $this->assertEqualsCanonicalizing(['public_access.update', 'public_access.view', 'site.update', 'site.view'], $designer->abilities());
        $this->assertContains('public_access.update', Role::builtIn(Role::ADMINISTRATOR)->abilities());
        $this->assertSame([], array_filter(Role::builtIn(Role::EDITOR)->abilities(), fn (string $ability) => str_starts_with($ability, 'public_access.')));
    }
}
