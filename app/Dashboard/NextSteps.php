<?php

namespace App\Dashboard;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Models\ApiKey;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublicAccess;

/**
 * What the site still lacks that this account can do something about, for the
 * dashboard to point at. A step goes away as soon as it is done.
 */
final class NextSteps
{
    public function __construct(
        private readonly SiteAccess $access,
        private readonly PublicAccess $publicAccess,
    ) {}

    /**
     * @return list<array{key: string, title: string, text: string, url: string}>
     */
    public function for(User $user): array
    {
        $steps = [];
        $hasModel = SchemaModel::query()->where('status', SchemaModel::ACTIVE)->exists();

        if (! $hasModel && $this->may($user, Ability::MODELS_VIEW, Ability::MODELS_CREATE)) {
            $steps[] = [
                'key' => 'model',
                'title' => 'Make your first model',
                'text' => 'A model is a kind of content, such as Page or News, and the fields each one has.',
                'url' => route('admin.models.index', absolute: false),
            ];
        }

        // An app that reads with a key needs nothing opened to the public.
        if ($hasModel
            && $this->may($user, Ability::PUBLIC_ACCESS_VIEW, Ability::PUBLIC_ACCESS_UPDATE)
            && $this->publicAccess->models() === []
            && ! ApiKey::query()->whereNull('revoked_at')->exists()) {
            $steps[] = [
                'key' => 'public',
                'title' => 'Choose what the public may read',
                'text' => 'Nothing is public yet. Pick the content visitors and apps may read.',
                'url' => route('admin.public-access.index', absolute: false),
            ];
        }

        if ($steps !== []
            && $this->may($user, Ability::USERS_VIEW, Ability::USERS_INVITE)
            && SiteUser::query()->count() <= 1) {
            $steps[] = [
                'key' => 'invite',
                'title' => 'Invite someone',
                'text' => 'Give an editor their own account instead of sharing yours.',
                'url' => route('admin.users.index', absolute: false),
            ];
        }

        return $steps;
    }

    private function may(User $user, string ...$abilities): bool
    {
        foreach ($abilities as $ability) {
            if (! $this->access->allows($user, $ability)) {
                return false;
            }
        }

        return true;
    }
}
