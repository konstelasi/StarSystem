<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Models\SiteUser;
use App\Models\User;
use App\Preview\PreviewAddress;
use App\Preview\PreviewPasses;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * The button on an entry's form that opens it on the outside website. One
 * scenario, because a StarDust test costs set-up and a drain however small.
 */
class EntryPreviewButtonTest extends TestCase
{
    use CrossSite, MakesApiContent, RefreshDatabase, UsesStarDust;

    public function test_it_opens_the_preview_address_with_a_code_for_who_may_view_the_entry()
    {
        config(['starsystem.multisite' => true]);
        $this->withoutVite();
        $pages = $this->contentModel('pages', [new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', required: true)]);
        $notes = $this->contentModel('notes', [new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', required: true)]);
        $this->drain();
        app(PublicAccess::class)->put(new PublicModel($pages->id, null));

        $draft = $this->add($pages, ['title' => 'Soon']);
        $gone = $this->add($pages, ['title' => 'Gone']);
        $note = $this->add($notes, ['title' => 'Private']);
        $entries = app(EntryManager::class);
        $entries->trash($pages, $entries->get($pages, $gone));

        $form = fn (SchemaModel $model, int $entry, ?Site $site = null) => $this->at($site, route('admin.models.entries.edit', ['model' => $model, 'entry' => $entry], false));
        $button = fn (SchemaModel $model, int $entry, ?Site $site = null) => $this->at($site, route('admin.models.entries.preview', ['model' => $model, 'entry' => $entry], false));
        $previewOn = fn (?string $host) => fn (Assert $page) => $page->component('admin/entries/Edit')->where('previewOn', $host);

        $this->get($button($pages, $draft))->assertRedirectContains('/login');

        $viewer = $this->memberWith(Role::builtIn(Role::VIEWER));
        $this->actingAs($viewer);

        // No address yet.
        $this->get($form($pages, $draft))->assertOk()->assertInertia($previewOn(null));
        $this->get($button($pages, $draft))->assertNotFound();

        app(PreviewAddress::class)->set('http://localhost:3000/preview?lang=id');
        $this->get($form($pages, $draft))->assertInertia($previewOn('localhost:3000'));

        $opened = $this->get($button($pages, $draft))->assertStatus(302)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $opened->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $opened->headers->get('Cache-Control'));
        $to = (string) $opened->headers->get('Location');
        $this->assertStringStartsWith('http://localhost:3000/preview?lang=id&preview_code=spc_', $to);
        $pass = app(PreviewPasses::class)->trade(Str::after($to, 'preview_code='));
        $this->assertSame([$pages->id, $draft], [$pass['entry']->modelId, $pass['entry']->entryId]);

        // Nothing to preview in the trash, or where the model is private.
        $this->get($button($pages, $gone))->assertNotFound();
        $this->get($button($pages, 999999))->assertNotFound();
        $this->get($form($notes, $note))->assertInertia($previewOn(null));
        $this->get($button($notes, $note))->assertNotFound();

        // Viewing one model is not viewing another.
        $keeper = Role::create(['tenant_id' => $this->site->id, 'name' => 'Keeper']);
        $keeper->syncAbilities([Ability::MEDIA_VIEW]);
        $keeper->syncModelAbilities([$notes->id => [Ability::ENTRIES_VIEW]]);
        $this->actingAs($this->memberWith($keeper))->get($button($pages, $draft))->assertForbidden();

        // Another site's address and this site's entry don't meet.
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $this->actingAs(User::factory()->installOwner()->create());
        $this->get($button($pages, $draft, $other))->assertNotFound();
    }

    private function at(?Site $site, string $path): string
    {
        return 'http://'.($site ?? $this->site)->domains[0].$path;
    }

    private function memberWith(Role $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }
}
