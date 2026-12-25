<?php

namespace Tests\Feature\Hooks;

use App\Models\Module;
use App\Models\SchemaModel;
use App\Models\User;
use App\Modules\ModuleManager;
use App\Slots\DashboardSlot;
use App\Slots\EntryFormSlot;
use App\Slots\Slot;
use App\Slots\SlotRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\AddsSlotParts;
use Tests\Concerns\InteractsWithModules;
use Tests\TestCase;

class SlotRendererTest extends TestCase
{
    use AddsSlotParts, InteractsWithModules, RefreshDatabase;

    private string $module;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryModulesFolder();
        $this->module = $this->addFixtureModule('Example');
        app(ModuleManager::class)->enable('example');
    }

    public function test_parts_show_by_number_and_a_part_with_nothing_to_show_is_left_out()
    {
        $this->bootModules();
        $this->addPart(DashboardSlot::class, 'Late', fn () => [], 20);
        $this->addPart(DashboardSlot::class, 'Hidden', fn () => null);
        $this->addPart(DashboardSlot::class, 'First', fn () => ['count' => 3], 5);

        $items = $this->render(new DashboardSlot);

        $this->assertSame(['example::First', 'example::ExampleNotice', 'example::Late'], array_column($items, 'component'));
        $this->assertSame(['count' => 3], $items[0]['props']);
        $this->assertSame($this->assetUrl('Example', 'components.js', '1.0.0'), $items[0]['src']);
    }

    public function test_a_part_that_throws_is_left_out_and_noted()
    {
        $this->bootModules();
        $this->addPart(DashboardSlot::class, 'Broken', fn () => throw new RuntimeException('The part broke.'), 5);

        $this->assertSame(['example::ExampleNotice'], array_column($this->render(new DashboardSlot), 'component'));

        $module = Module::where('slug', 'example')->sole();
        $this->assertTrue($module->enabled);
        $this->assertStringStartsWith('Its part on an admin page failed: RuntimeException: The part broke.', (string) $module->last_error);
    }

    public function test_a_module_built_for_another_ui_version_shows_nothing()
    {
        $manifest = $this->module.'/module.json';
        File::put($manifest, str_replace('"ui": 1', '"ui": 2', File::get($manifest)));
        $this->bootModules();

        $this->assertSame([], $this->render(new DashboardSlot));
        $this->assertStringContainsString('version 2 of the UI contract', (string) Module::where('slug', 'example')->sole()->last_error);
    }

    public function test_a_part_beside_the_entry_form_gets_the_model_and_the_entry()
    {
        $this->bootModules();
        $model = new SchemaModel(['slug' => 'articles', 'label' => 'Articles']);
        $this->addPart(EntryFormSlot::class, 'Beside', fn (Slot $slot) => $slot instanceof EntryFormSlot
            ? ['model' => $slot->model->slug, 'entry' => $slot->entryId]
            : null);

        $this->assertSame(['model' => 'articles', 'entry' => 41], $this->render(new EntryFormSlot($model, 41))[0]['props']);
        $this->assertSame(['model' => 'articles', 'entry' => null], $this->render(new EntryFormSlot($model, null))[0]['props']);
    }

    public function test_only_a_module_can_add_a_part()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('only a module can add one');

        DashboardSlot::add('core.part', 'Nothing');
    }

    /**
     * @return list<array{component: string, props: array<string, mixed>, src: string}>
     */
    private function render(Slot $slot): array
    {
        return app(SlotRenderer::class)->render($slot, User::factory()->create());
    }
}
