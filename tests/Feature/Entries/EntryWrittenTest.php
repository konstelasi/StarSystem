<?php

namespace Tests\Feature\Entries;

use App\Entries\EntryChange;
use App\Entries\EntryManager;
use App\Entries\EntryWritten;
use App\Hooks\HookRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * One scenario, because a StarDust test costs set-up however small.
 */
class EntryWrittenTest extends TestCase
{
    use RefreshDatabase, UsesStarDust;

    public function test_every_write_is_announced_and_a_failing_listener_stops_nothing()
    {
        Exceptions::fake();

        $model = $this->registerModel('articles');
        $entries = app(EntryManager::class);
        $heard = [];

        EntryWritten::listen(fn () => throw new RuntimeException('A listener failed.'), 5);
        EntryWritten::listen(function (EntryWritten $event) use (&$heard, $model) {
            $this->assertSame($model->id, $event->model->id);
            $this->assertSame($this->site->id, $event->model->tenant_id);
            $heard[] = [$event->change, $event->entryId, $event->by];
        });

        $id = $entries->create($model, ['title' => 'Hello'], 7);
        $entries->update($model, $id, ['title' => 'Changed'], 8);
        $this->assertSame('Changed', $entries->get($model, $id)->fields['title']);

        $entries->trash($model, $entries->get($model, $id), 7);
        $this->assertTrue($entries->isTrashed($entries->get($model, $id)));

        $entries->restore($model, $entries->get($model, $id), 8);
        $this->assertFalse($entries->isTrashed($entries->get($model, $id)));

        $entries->trash($model, $entries->get($model, $id));
        $entries->delete($model, $entries->get($model, $id));
        $this->assertNull($entries->get($model, $id));

        $this->assertSame([
            [EntryChange::Created, $id, 7],
            [EntryChange::Updated, $id, 8],
            [EntryChange::Trashed, $id, 7],
            [EntryChange::Restored, $id, 8],
            [EntryChange::Trashed, $id, null],
            [EntryChange::Deleted, $id, null],
        ], $heard);

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'A listener failed.');

        // A listener that saves the entry again hears its own write, up to a depth.
        $heard = $saves = 0;
        app()->instance(HookRegistry::class, new HookRegistry(app()));
        $id = $entries->create($model, ['title' => 'Echo']);
        EntryWritten::listen(function (EntryWritten $event) use ($entries, $model, &$saves) {
            $saves++;
            $entries->update($model, $event->entryId, ['title' => "Echo {$saves}"]);
        });
        $entries->update($model, $id, ['title' => 'Start']);

        $this->assertSame(6, $saves);
        $this->assertSame('Echo 6', $entries->get($model, $id)->fields['title']);
    }
}
