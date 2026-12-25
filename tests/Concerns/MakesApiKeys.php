<?php

namespace Tests\Concerns;

use App\Access\SiteAccess;
use App\Api\ApiKeys;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Sites\CurrentSite;

/**
 * Models, people and keys for tests that never read an entry, so none of
 * this needs StarDust.
 */
trait MakesApiKeys
{
    private function keys(): ApiKeys
    {
        return app(ApiKeys::class);
    }

    private function model(string $slug): SchemaModel
    {
        static $next = 9700;

        return SchemaModel::create(['stardust_model_id' => ++$next, 'slug' => $slug, 'label' => ucfirst($slug)]);
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<int, list<string>>  $models  By model id.
     */
    private function person(array $abilities, array $models = []): User
    {
        static $next = 0;

        $role = Role::create(['tenant_id' => app(CurrentSite::class)->tenantId(), 'name' => 'Role '.++$next]);
        $role->syncAbilities($abilities);
        $role->syncModelAbilities($models);

        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    /**
     * @param  list<string>  $files
     * @param  array<int, list<string>>  $models
     */
    private function token(User $maker, array $files = [], array $models = [], string $name = 'Booking form'): string
    {
        return $this->keys()->create($maker, $name, $files, $models)['token'];
    }
}
