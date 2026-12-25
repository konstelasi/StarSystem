<?php

namespace Tests\Feature\Files;

use App\Entries\EntryManager;
use App\Files\File;
use App\Files\FileStore;
use App\Models\Site;
use App\Models\User;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * One scenario, because a StarDust test costs set-up however small.
 */
class FileUsesTest extends TestCase
{
    use FakeUploads, ManagesTestModels, RefreshDatabase, UsesStarDust;

    public function test_a_file_names_the_entries_that_use_it()
    {
        config(['starsystem.multisite' => true]);
        Storage::fake('files');
        $model = $this->create('products', 'Products');
        $entries = app(EntryManager::class);
        $oven = app(FileStore::class)->store($this->png('oven.png'));
        $plan = app(FileStore::class)->store($this->pdf('plan.pdf'));
        $this->actingAs(User::factory()->installOwner()->create());

        // As a file field holds it, and as a link in formatted text does.
        $first = $entries->create($model, ['title' => 'Bread oven', 'body' => strtoupper($oven->uuid)]);
        $second = $entries->create($model, ['title' => 'Pizza oven', 'body' => "<img src=\"/files/{$oven->uuid}/oven.png\">"]);

        $this->assertUses($oven, ['Pizza oven', 'Bread oven']);
        $this->assertUses($plan, []);

        $entries->update($model, $first, ['title' => 'Bread oven', 'body' => $plan->uuid]);
        $this->assertUses($oven, ['Pizza oven']);
        $this->assertUses($plan, ['Bread oven']);

        $entries->trash($model, $entries->get($model, $second));
        $this->assertUses($oven, []);

        $entries->restore($model, $entries->get($model, $second));
        $this->assertUses($oven, ['Pizza oven']);

        // A logo is kept in the site's settings, where no entry shows it.
        app(CurrentSite::class)->changeSettings(fn (array $settings) => [...$settings, 'frontend' => ['logo' => $plan->uuid]]);
        Site::create(['name' => 'Other', 'domains' => ['other.test'], 'settings' => ['frontend' => ['logo' => $oven->uuid]]]);

        $this->assertUses($plan, ['Bread oven'], settings: true);
        $this->assertUses($oven, ['Pizza oven']);
    }

    /**
     * @param  list<string>  $titles
     */
    private function assertUses(File $file, array $titles, bool $settings = false): void
    {
        $this->getJson($this->url('admin.api.files.uses', ['uuid' => $file->uuid]))
            ->assertOk()
            ->assertJsonPath('total', count($titles))
            ->assertJsonPath('entries.*.title', $titles)
            ->assertJsonPath('settings', $settings)
            ->assertJsonPath('trashDays', 30);
    }
}
