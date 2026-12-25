<?php

namespace Tests\Feature\Entries;

use App\Entries\EntryChange;
use App\Entries\EntryManager;
use App\Entries\EntryWritten;
use App\Hooks\Hook;
use App\Models\Site;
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
        EntryWritten::listen(function (EntryWritten $event, ?Site $site) use (&$heard, $model) {
            $this->assertSame($model->id, $event->model->id);
            $this->assertSame($this->site->id, $site?->id);
            $heard[] = [$event->change, $event->entryId, $event->by];
        });
        // Added without listen(), so nothing but the manager can catch it.
        Hook::addAction(EntryWritten::class, fn () => throw new RuntimeException('A bare callback failed.'), 20);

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
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'A bare callback failed.');
    }
}
