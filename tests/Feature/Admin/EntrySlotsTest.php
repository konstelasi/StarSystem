<?php

namespace Tests\Feature\Admin;

use App\Entries\EntryManager;
use App\Models\SchemaModel;
use App\Models\User;
use App\Modules\ModuleManager;
use App\Slots\EntryFormSlot;
use App\Slots\EntryListSlot;
use App\Slots\Slot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\AddsSlotParts;
use Tests\Concerns\CrossSite;
use Tests\Concerns\InteractsWithModules;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

class EntrySlotsTest extends TestCase
{
    use AddsSlotParts, CrossSite, InteractsWithModules, ManagesTestModels, RefreshDatabase, UsesStarDust;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        $this->useTemporaryModulesFolder();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_the_entry_pages_show_what_modules_add_to_them()
    {
        $this->addFixtureModule('Example');
        app(ModuleManager::class)->enable('example');
        $this->bootModules();

        $asked = [];
        $record = function (Slot $slot) use (&$asked) {
            $asked[] = $slot;

            return [];
        };
        $this->addPart(EntryListSlot::class, 'Above', $record);
        $this->addPart(EntryFormSlot::class, 'Beside', $record);

        $model = $this->create('articles', 'Articles');
        $entry = app(EntryManager::class)->create($model, ['title' => 'Open day'], null);
        $this->drain();
        $this->actingAs(User::factory()->installOwner()->create());

        $page = fn (string $route, array $parameters, string $prop, array $components) => $this->get($this->url($route, $parameters))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where($prop, fn ($items) => collect($items)->pluck('component')->all() === $components));

        $page('admin.models.entries.index', ['model' => $model], 'hookSlots.entry_list', ['example::Above']);
        $page('admin.models.entries.trash', ['model' => $model], 'hookSlots.entry_list', []);
        $page('admin.models.entries.create', ['model' => $model], 'hookSlots.entry_form', ['example::Beside']);
        $page('admin.models.entries.edit', ['model' => $model, 'entry' => $entry], 'hookSlots.entry_form', ['example::Beside']);

        $this->assertSame([null, $entry], [$asked[1]->entryId, $asked[2]->entryId]);

        // Another site's model is not found, so no part ever hears of it.
        $other = $this->makeSite('other.test');
        $this->asSite($other);
        $theirs = SchemaModel::query()->create(['slug' => 'theirs', 'label' => 'Theirs', 'stardust_model_id' => 999999]);
        $this->asSite($this->site);
        $asked = [];

        $this->get($this->url('admin.models.entries.create', ['model' => $theirs]))->assertNotFound();
        $this->assertSame([], $asked);
    }
}
