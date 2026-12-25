<?php

namespace Tests\Feature\Entries;

use App\Access\Ability;
use App\Entries\EntryCheck;
use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Entries\EntryProposals;
use App\Entries\EntryToCheck;
use App\Models\ApiKey;
use App\Models\EntryProposal;
use App\Models\EntryVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Whole scenarios, because a StarDust test costs set-up however small.
 */
class EntryProposalsTest extends TestCase
{
    use MakesApiContent, RefreshDatabase, UsesStarDust;

    public function test_a_proposal_waits_until_a_person_saves_it_as_their_own()
    {
        $this->openBakery();
        $this->keyFor([$this->posts->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]]);
        $key = ApiKey::query()->firstOrFail();
        $owner = User::factory()->create(['is_install_owner' => true]);
        $proposals = app(EntryProposals::class);
        $entries = app(EntryManager::class);
        $id = $this->add($this->posts, ['title' => 'Opening hours', 'body' => '<p>Until nine.</p>', 'published' => 1]);
        $entry = fn () => $entries->get($this->posts, $id);
        $suggest = fn (array $values) => $proposals->keep($this->posts, $entry(), $key->id, $values, 'We close at eight.');

        $this->assertNull($suggest(['title' => 'Opening hours', 'published' => 1]), 'Nothing would change.');
        $first = $suggest(['title' => 'Opening hours', 'body' => '<p>Until eight.</p>']);
        $this->assertSame(['<p>Until nine.</p>'], array_column($first->changes, 'before'));
        $second = $suggest(['body' => '<p>Until 8 pm.</p>']);
        $this->assertSame([$second->id], EntryProposal::query()->pluck('id')->all(), 'The first one is replaced.');
        $this->assertSame(1, $entries->version($entry()), 'Nothing has changed yet.');

        [$shown] = $proposals->forPage($this->posts, $entry(), $owner);
        $this->assertSame(['body' => '<p>Until 8 pm.</p>'], $shown['after']);
        $this->assertSame([[], null], [$shown['stale'], $shown['blocked']]);

        // Another field may move on. The one it starts from may not.
        $entries->update($this->posts, $id, ['title' => 'Hours', 'body' => '<p>Until nine.</p>', 'published' => 1]);
        $this->assertSame([], $proposals->forPage($this->posts, $entry(), $owner)[0]['stale']);
        $entries->update($this->posts, $id, ['title' => 'Hours', 'body' => '<p>Until ten.</p>', 'published' => 1]);
        $this->assertSame(['Body'], $proposals->forPage($this->posts, $entry(), $owner)[0]['stale']);
        $this->assertStringContainsString('Body was changed', (string) $proposals->accept($this->posts, $id, $second, $owner));
        $entries->update($this->posts, $id, ['title' => 'Hours', 'body' => '<p>Until nine.</p>', 'published' => 1]);

        // What a module's check refuses is refused when a person accepts.
        app(EntryChecks::class)->add('evenings', new class implements EntryCheck
        {
            public function problems(EntryToCheck $entry): array
            {
                return str_contains((string) ($entry->fields['body'] ?? ''), 'evening') ? ['body' => ['No evenings.']] : [];
            }
        });
        $this->assertSame('No evenings.', $proposals->accept($this->posts, $id, $suggest(['body' => '<p>Until the evening.</p>']), $owner));
        $this->assertSame('<p>Until nine.</p>', $entry()->fields['body']);

        // A value the field's own rules refuse, as when they became stricter.
        $empty = $suggest(['title' => null]);
        $this->assertStringContainsString('Title', (string) $proposals->accept($this->posts, $id, $empty, $owner));

        $good = $suggest(['body' => '<p>Until eight.</p>']);
        $version = $entries->version($entry());
        $this->assertNull($proposals->accept($this->posts, $id, $good, $owner));
        $this->assertSame(['Hours', '<p>Until eight.</p>', 1], [$entry()->fields['title'], $entry()->fields['body'], (int) $entry()->fields['published']]);
        $this->assertSame([$version + 1, $owner->id, null], [$entries->version($entry()), $entries->updatedBy($entry()), $entries->updatedByKey($entry())]);
        $this->assertSame($version, EntryVersion::query()->max('version'), 'What it replaced is in the history.');
        $this->assertSame([EntryProposal::ACCEPTED, $owner->id], [$good->refresh()->status, $good->decided_by]);
        $this->assertSame('This suggestion is no longer waiting.', $proposals->accept($this->posts, $id, $good, $owner));
        $this->assertSame([], $proposals->forPage($this->posts, $entry(), $owner));

        // Fifty may wait for a key, and the one for this entry doesn't count.
        $suggest(['body' => '<p>Closed.</p>']);
        $row = EntryProposal::query()->where('status', EntryProposal::WAITING)->firstOrFail();
        foreach (range(1, 49) as $n) {
            $row->replicate()->fill(['entry_id' => 9000 + $n])->save();
        }
        $this->assertSame([false, true], [$proposals->full($key->id, $id), $proposals->full($key->id, 8000)]);

        // Decided ones go after a month, the others after three.
        $this->assertSame(0, $proposals->prune());
        $this->travel(31)->days();
        $this->assertSame(1, $proposals->prune());
        $this->travel(60)->days();
        $this->assertSame(50, $proposals->prune());

        // Whatever holds old values of an entry goes when its history or the
        // entry itself does.
        CarbonImmutable::setTestNow();
        $suggest(['body' => '<p>Closed.</p>']);
        $entries->forgetVersions($id);
        $this->assertSame(0, EntryProposal::query()->count());
        $suggest(['body' => '<p>Closed.</p>']);
        $entries->trash($this->posts, $entry());
        $this->assertStringContainsString('in the trash', (string) $proposals->accept($this->posts, $id, EntryProposal::query()->firstOrFail(), $owner));
        $entries->delete($this->posts, $entry());
        $this->assertSame(0, EntryProposal::query()->count());
    }
}
