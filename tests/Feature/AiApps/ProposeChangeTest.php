<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\AiApps\AiAppsSwitch;
use App\Entries\EntryManager;
use App\Models\AiAppSave;
use App\Models\ApiKey;
use App\Models\EntryProposal;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\SpeaksMcp;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * One long scenario, because a StarDust test costs set-up however small.
 */
class ProposeChangeTest extends TestCase
{
    use MakesApiContent, RefreshDatabase, SpeaksMcp, UsesStarDust;

    private const DRAFTS = [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE];

    public function test_an_app_that_may_not_publish_suggests_a_change_to_a_page_that_is_online()
    {
        $this->openBakery();
        app(AiAppsSwitch::class)->set(true);
        $root = "https://{$this->site->domains[0]}";
        $token = $this->keyFor([$this->posts->id => self::DRAFTS]);
        $key = ApiKey::query()->firstOrFail();
        $use = fn (string $tool, array $arguments) => $this->tool($token, $tool, $arguments, $root);
        $id = $this->add($this->posts, ['title' => 'Contact', 'body' => '<p>Open until 9.</p>', 'published' => 1]);
        $propose = fn (array $with) => $use('propose_change', ['model' => 'posts', 'id' => $id, 'version' => 1, 'reason' => ' We close at 8 now. ', ...$with]);
        $entry = fn () => app(EntryManager::class)->get($this->posts, $id);

        $refused = $use('update_entry', ['model' => 'posts', 'id' => $id, 'version' => 1, 'fields' => ['body' => '<p>Open until 8.</p>']]);
        $this->assertToolRefused($refused, 'permission_denied', '/arguments/id');
        $this->assertStringContainsString('Use propose_change', $refused['message']);

        $made = $propose(['replace' => [['field' => 'body', 'find' => 'until 9', 'with' => 'until 8']]]);
        $this->assertStringContainsString('Nothing has changed yet', $made['message']);
        $this->assertSame("{$root}/admin/models/{$this->posts->id}/entries/{$id}", $made['review_url']);
        $this->assertSame(['id' => $id, 'model' => 'posts', 'version' => 1], $made['site_content']);
        $this->assertSame(['<p>Open until 9.</p>', 1], [$entry()->fields['body'], app(EntryManager::class)->version($entry())], 'The page is as it was.');
        $first = EntryProposal::query()->firstOrFail();
        $this->assertSame([$key->id, $id, 'We close at 8 now.', EntryProposal::WAITING], [$first->key_id, $first->entry_id, $first->reason, $first->status]);
        $this->assertSame(['<p>Open until 8.</p>'], array_column($first->changes, 'after'));

        // What it sends is checked now, so it can correct itself.
        $this->assertToolRefused($propose(['fields' => ['published' => false]]), 'request_malformed', '/arguments/fields/published');
        $this->assertToolRefused($propose(['fields' => ['title' => '']]), 'validation_failed', '/arguments/fields/title');
        $this->assertToolRefused($propose(['fields' => ['colour' => 'red']]), 'validation_failed', '/arguments/fields/colour');
        $this->assertToolRefused($propose(['fields' => ['title' => 'Contact']]), 'request_malformed', '/arguments');
        $this->assertToolRefused($propose([]), 'request_malformed', '/arguments');
        $this->assertToolRefused($propose(['version' => 7, 'fields' => ['title' => 'x']]), 'version_conflict', '/arguments/version');
        $this->assertToolRefused($use('propose_change', ['model' => 'authors', 'id' => 1, 'version' => 1, 'reason' => 'x', 'fields' => ['name' => 'x']]), 'model_not_found', '/arguments/model');
        $this->assertSame([$first->id], EntryProposal::query()->pluck('id')->all());

        // A second one takes its place.
        $propose(['fields' => ['title' => 'Find us']]);
        $this->assertSame([['Find us']], EntryProposal::query()->get()->map(fn (EntryProposal $p) => array_column($p->changes, 'after'))->all());
        $this->assertSame(['propose_change', 'propose_change'], AiAppSave::query()->pluck('tool')->all());

        $row = EntryProposal::query()->firstOrFail();
        foreach (range(1, 49) as $n) {
            $row->replicate()->fill(['entry_id' => 9000 + $n])->save();
        }
        $other = $this->add($this->posts, ['title' => 'Another', 'published' => 1]);
        $full = $use('propose_change', ['model' => 'posts', 'id' => $other, 'version' => 1, 'reason' => 'x', 'fields' => ['title' => 'New']]);
        $this->assertSame('rate_limited', $full['code']);
        $this->assertStringContainsString('50 suggestions of this connection are waiting', $full['message']);
        $this->assertArrayNotHasKey('code', $propose(['fields' => ['title' => 'Still allowed']]), 'The one for this entry is replaced, not added.');
    }

    public function test_a_suggestion_changes_one_block_of_a_page_that_is_online()
    {
        config(['starsystem.multisite' => true]);
        $pages = $this->contentModel('pages', [
            new FieldSpec((string) Str::uuid(), 'content', 'Content', 'blocks'),
        ]);
        $this->drain();
        app(PublicAccess::class)->put(new PublicModel($pages->id, null));
        app(AiAppsSwitch::class)->set(true);
        $root = "https://{$this->site->domains[0]}";
        $token = $this->keyFor([$pages->id => self::DRAFTS]);
        $id = $this->add($pages, ['content' => [
            ['id' => 'text0001', 'type' => 'text', 'data' => ['body' => '<p>Open until 9.</p>']],
            ['id' => 'text0002', 'type' => 'text', 'data' => ['body' => '<p>Bring a bag.</p>']],
        ]]);
        $held = fn () => app(EntryManager::class)->get($pages, $id)->fields['content'];
        $before = $held();
        $sent = ['model' => 'pages', 'id' => $id, 'version' => 1, 'replace' => [['field' => 'content.text0001.body', 'find' => '9', 'with' => '8']]];

        $refused = $this->tool($token, 'update_entry', $sent, $root);
        $this->assertToolRefused($refused, 'permission_denied', '/arguments/id');
        $this->assertStringContainsString('Use propose_change', $refused['message']);

        $made = $this->tool($token, 'propose_change', [...$sent, 'reason' => 'We close at 8 now.'], $root);
        $this->assertStringContainsString('Nothing has changed yet', $made['message']);
        $this->assertEquals($before, $held());
        [$after] = array_column(EntryProposal::query()->firstOrFail()->changes, 'after');
        $this->assertEquals([[...$before[0], 'data' => ['body' => '<p>Open until 8.</p>']], $before[1]], $after);
    }
}
