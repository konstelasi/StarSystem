<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\AiApps\AiAppsSwitch;
use App\Entries\ChecksPage;
use App\Entries\EntryManager;
use App\Entries\PageChecks;
use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\SchemaModel;
use App\Modules\SafeMode;
use App\Schema\FieldSpec;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\SpeaksMcp;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * The tool with a check of its own, so it is tested without a module that
 * draws pages.
 */
class CheckingToolTest extends TestCase
{
    use MakesApiContent, RefreshDatabase, SpeaksMcp, UsesStarDust;

    private string $root;

    /** @var list<int> The entries the check was asked about, in order. */
    private array $asked = [];

    /** @var Closure(int): (list<string>|null) */
    private Closure $answer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        app(AiAppsSwitch::class)->set(true);
        $this->root = "https://{$this->site->domains[0]}";
        $this->answer = fn (int $id) => ["Something is wrong on page {$id}."];

        $check = new class(function (int $id) {
            $this->asked[] = $id;

            return ($this->answer)($id);
        }) implements ChecksPage
        {

            public function __construct(private readonly Closure $answer) {}

            public function problems(SchemaModel $model, int $entryId): ?array
            {
                return ($this->answer)($entryId);
            }
        };
        app(HookRegistry::class)->asOwner(new Owner('shop', 'Shop', ['page_check']), fn () => app(PageChecks::class)->add('shop.page', $check));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function check(string $token, array $arguments): array
    {
        return $this->tool($token, 'check_pages', $arguments, $this->root);
    }

    public function test_an_app_goes_through_the_pages_of_a_model()
    {
        $notes = $this->contentModel('notes', [new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text')]);
        $this->drain();
        $ids = array_map(fn (int $n) => $this->add($notes, ['title' => "Note {$n}"]), range(1, 27));
        $newest = array_reverse($ids);
        $key = $this->keyFor([$notes->id => [Ability::ENTRIES_VIEW]]);

        // Only the ones with something to fix are listed. One without a page
        // still counts as checked.
        $this->answer = fn (int $id) => match ($id) {
            $ids[26] => ['A dead link.', 'Old text.'],
            $ids[25] => [],
            $ids[24] => null,
            $ids[0] => ['Found at the end.'],
            default => [],
        };
        $first = $this->check($key, ['model' => 'notes']);
        $this->assertSame([25, 1], [$first['checked'], $first['without_page']]);
        $this->assertSame(array_slice($newest, 0, 25), $this->asked);
        $this->assertSame([[
            'id' => $ids[26],
            'title' => 'Note 27',
            'review_url' => "{$this->root}/admin/models/{$notes->id}/entries/{$ids[26]}",
            'problems' => ['A dead link.', 'Old text.'],
        ]], $first['site_content']);

        // The cursor goes on where it stopped.
        $this->asked = [];
        $rest = $this->check($key, ['model' => 'notes', 'cursor' => $first['next_cursor']]);
        $this->assertSame([2, 0, null, [$ids[1], $ids[0]]], [$rest['checked'], $rest['without_page'], $rest['next_cursor'], $this->asked]);
        $this->assertSame(['Found at the end.'], $rest['site_content'][0]['problems']);
        $this->assertToolRefused($this->check($key, ['model' => 'notes', 'cursor' => 'x']), 'cursor_invalid', '/arguments/cursor');

        // One entry alone.
        $this->asked = [];
        $one = $this->check($key, ['model' => 'notes', 'id' => $ids[0]]);
        $this->assertSame([1, null, [$ids[0]], ['Note 1']], [$one['checked'], $one['next_cursor'], $this->asked, array_column($one['site_content'], 'title')]);
        $this->assertToolRefused($this->check($key, ['model' => 'notes', 'id' => 999999999]), 'entry_not_found', '/arguments/id');

        // A slow site is left after the batch in which the time ran out.
        $this->freezeTime();
        $this->asked = [];
        $this->answer = function () {
            $this->travel(1)->seconds();

            return [];
        };
        $slow = $this->check($key, ['model' => 'notes']);
        $this->assertSame([5, 5], [$slow['checked'], count($this->asked)]);
        $this->assertNotNull($slow['next_cursor']);
        $this->travelBack();

        // Many long sentences end a call early, so the answer stays readable.
        $this->answer = fn () => array_map(fn (int $n) => "{$n} ".str_repeat('é', 300), range(1, 10));
        $long = $this->check($key, ['model' => 'notes']);
        $this->assertSame(10, $long['checked']);
        $this->assertNotNull($long['next_cursor']);
    }

    public function test_a_key_checks_only_what_it_may_read()
    {
        $this->openBakery();
        $draft = $this->add($this->posts, ['title' => 'Secret bun', 'published' => 0]);
        $public = $this->add($this->posts, ['title' => 'Bread', 'published' => 1]);
        $gone = $this->add($this->posts, ['title' => 'Old', 'published' => 1]);
        $published = $this->keyFor([$this->posts->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED]]);
        $all = $this->keyFor([$this->posts->id => [Ability::ENTRIES_VIEW]]);
        app(EntryManager::class)->trash($this->posts, app(EntryManager::class)->get($this->posts, $gone));

        $this->assertSame([$public, $draft], array_column($this->check($all, ['model' => 'posts'])['site_content'], 'id'));

        $this->asked = [];
        $seen = $this->check($published, ['model' => 'posts']);
        $this->assertSame([[$public], [$public], 1], [array_column($seen['site_content'], 'id'), $this->asked, $seen['checked']]);
        $this->assertStringNotContainsString('Secret', (string) json_encode($seen));
        $this->assertSame(
            $this->check($published, ['model' => 'posts', 'id' => 999999999]),
            $this->check($published, ['model' => 'posts', 'id' => $draft]),
        );

        $other = $this->keyFor([$this->authors->id => [Ability::ENTRIES_VIEW]]);
        $this->assertToolRefused($this->check($other, ['model' => 'posts']), 'model_not_found', '/arguments/model');
        $writer = $this->keyFor([$this->posts->id => [Ability::ENTRIES_CREATE]]);
        $this->assertToolRefused($this->check($writer, ['model' => 'posts']), 'permission_denied');
        $this->assertSame([$public], $this->asked);

        $this->mock(SafeMode::class, fn (MockInterface $mock) => $mock->shouldReceive('note')->once()->withArgs(fn (string $slug) => $slug === 'shop'));
        $this->answer = fn () => throw new RuntimeException('Broken.');
        $failed = $this->check($all, ['model' => 'posts']);
        $this->assertToolRefused($failed, 'server_error');
        $this->assertSame('The check failed on this site. Nothing was changed.', $failed['message']);
    }
}
