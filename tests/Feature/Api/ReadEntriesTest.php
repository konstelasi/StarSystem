<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Entries\EntryManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Whole scenarios, because a StarDust test costs a set-up and a drain however
 * small. The shapes are the examples the contract shows.
 */
class ReadEntriesTest extends TestCase
{
    use MakesApiContent, RefreshDatabase, UsesStarDust;

    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    public function test_what_each_caller_reads()
    {
        $this->openBakery();
        $photo = $this->photo();
        $rina = $this->add($this->authors, ['name' => 'Rina Santoso']);
        $order = $this->add($this->orders, ['buyer' => 'Budi']);
        $hello = $this->add($this->posts, [
            'title' => 'Hello', 'body' => '<p>We bake at <strong>five</strong>.</p><script>steal()</script>', 'event_day' => '2026-12-31 00:00:00',
            'starts_at' => '2026-12-31 10:00:00', 'price' => 12.5, 'tags' => ['bread', 'news'], 'published' => 1, 'author' => $rina, 'order' => $order, 'cover' => $photo->uuid,
        ]);
        $draft = $this->add($this->posts, ['title' => 'Secret plan', 'published' => 0]);
        $bare = $this->add($this->posts, ['title' => 'Bare', 'published' => 1]);

        // The whole entry, as the contract shows it.
        $entry = $this->api('GET', "entries/posts/{$hello}")->assertOk()->json('data');
        $this->assertSame(['id', 'model', 'published', 'created_at', 'updated_at', 'trashed_at', 'version', 'fields'], array_keys($entry));
        $this->assertMatchesRegularExpression(self::TIME, $entry['created_at']);
        $this->assertSame($entry['created_at'], $entry['updated_at']);
        $this->assertSame([$hello, 'posts', true, null, 1], [$entry['id'], $entry['model'], $entry['published'], $entry['trashed_at'], $entry['version']]);
        $this->assertSame([
            'title' => 'Hello',
            'body' => '<p>We bake at <strong>five</strong>.</p>',
            'event_day' => '2026-12-31',
            'starts_at' => '2026-12-31T10:00:00Z',
            'price' => 12.5,
            'tags' => ['bread', 'news'],
            'published' => true,
            'author' => ['id' => $rina, 'label' => 'Rina Santoso'],
            // A private model, so only the id is told.
            'order' => ['id' => $order, 'label' => null],
            'cover' => [
                'id' => $photo->uuid, 'name' => 'oven.jpg', 'url' => "http://{$this->site->domains[0]}/files/{$photo->uuid}/oven.jpg", 'mime' => 'image/jpeg',
                'size' => 182044, 'width' => 1600, 'height' => 1067, 'alt' => 'Bread in a stone oven',
            ],
        ], $entry['fields']);

        // Every field is there when nothing is in it.
        $this->assertSame(
            ['title' => 'Bare', 'body' => null, 'event_day' => null, 'starts_at' => null, 'price' => null, 'tags' => [], 'published' => true, 'author' => null, 'order' => null, 'cover' => null],
            $this->api('GET', "entries/posts/{$bare}")->json('data.fields'),
        );
        $this->assertSame('{"title":"Bare"}', json_encode($this->api('GET', "entries/posts/{$bare}?fields=title")->json('data.fields')));

        // A list gives each entry as reading it alone does, its version included.
        app(EntryManager::class)->update($this->posts, $bare, ['title' => 'Bare', 'price' => 3, 'published' => 1]);
        $alone = $this->api('GET', "entries/posts/{$bare}")->assertJsonPath('data.version', 2)->json('data');
        $this->assertSame([$alone, $entry], $this->api('GET', 'entries/posts')->json('data'));

        // A draft looks like nothing at all, and so does a private model.
        $missing = $this->api('GET', 'entries/posts/999999999')->assertNotFound()->json();
        $this->assertSame('entry_not_found', $missing['code']);
        $this->assertSame($missing, $this->api('GET', "entries/posts/{$draft}")->assertNotFound()->json());
        $this->assertSame($missing, $this->api('GET', "entries/posts/0{$hello}")->assertNotFound()->json());
        $this->assertSame($this->api('GET', 'entries/nothing')->assertNotFound()->json(), $this->api('GET', 'entries/orders')->assertNotFound()->json());
        $this->assertSame([$bare, $hello], $this->ids($this->api('GET', 'entries/posts')->assertOk()));
        $this->assertRefused($this->api('GET', 'entries/posts?trashed=true'), 401, 'key_required');

        // A key that sees everything gets the draft and the trash as well.
        $all = $this->keyFor([$this->posts->id => [Ability::ENTRIES_VIEW], $this->orders->id => [Ability::ENTRIES_VIEW]]);
        app(EntryManager::class)->trash($this->posts, app(EntryManager::class)->get($this->posts, $bare));
        $this->assertSame([$draft, $hello], $this->ids($this->api('GET', 'entries/posts', key: $all)->assertOk()));
        $this->assertSame([$bare], $this->ids($this->api('GET', 'entries/posts?trashed=true', key: $all)));
        $this->assertFalse($this->api('GET', "entries/posts/{$draft}", key: $all)->json('data.published'));
        $trashed = $this->api('GET', "entries/posts/{$bare}", key: $all)->assertOk()->json('data');
        $this->assertFalse($trashed['published']);
        $this->assertMatchesRegularExpression(self::TIME, $trashed['trashed_at']);
        // Its links are named by what the key can read, which leaves the public authors out.
        $this->assertSame(['author' => ['id' => $rina, 'label' => null], 'order' => ['id' => $order, 'label' => 'Budi']], $this->api('GET', "entries/posts/{$hello}?fields=author,order", key: $all)->json('data.fields'));
        $this->api('GET', 'entries/authors', key: $all)->assertNotFound();

        // One that sees published entries gets no more than anyone.
        $some = $this->keyFor([$this->posts->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED], $this->orders->id => [Ability::ENTRIES_CREATE]]);
        $this->assertSame([$hello], $this->ids($this->api('GET', 'entries/posts', key: $some)));
        $this->assertSame([$hello], $this->ids($this->api('GET', 'entries/posts?filter[published]=true', key: $some)));
        $this->assertSame([], $this->ids($this->api('GET', 'entries/posts?filter[published]=false', key: $some)));
        $this->api('GET', "entries/posts/{$draft}", key: $some)->assertNotFound();
        $this->assertRefused($this->api('GET', 'entries/posts?trashed=true', key: $some), 403, 'permission_denied', '/query/trashed', ['permission' => 'see_all']);
        $this->assertRefused($this->api('GET', 'entries/orders', key: $some), 403, 'permission_denied', null, ['permission' => 'see_published']);

        $this->describesItsModels($some);
        $this->answersCheaply($rina, $photo->uuid);
    }

    private function describesItsModels(string $key): void
    {
        $this->assertSame(['authors', 'posts'], $this->api('GET', 'models')->assertOk()->json('data.*.name'));
        $this->api('GET', 'models/orders')->assertNotFound();

        $posts = $this->api('GET', 'models/posts')->assertOk()->json('data');
        $fields = array_column($posts['fields'], null, 'name');
        unset($posts['fields']);
        $this->assertSame(['name' => 'posts', 'label' => 'Posts', 'public' => true, 'published_field' => 'published', 'permissions' => ['see_published']], $posts);
        $this->assertSame(['name' => 'title', 'label' => 'Title', 'type' => 'text', 'help' => 'Shown at the top of the page.', 'required' => true, 'multiple' => false, 'filterable' => true, 'settings' => ['max_length' => 4096]], $fields['title']);
        $this->assertSame(['name' => 'author', 'label' => 'Author', 'type' => 'relation', 'help' => null, 'required' => false, 'multiple' => false, 'filterable' => false, 'settings' => ['links_to' => 'authors']], $fields['author']);
        $this->assertSame(['links_to' => null], $fields['order']['settings']);
        $this->assertSame(['whole' => false, 'min' => null, 'max' => null, 'step' => null], $fields['price']['settings']);
        $this->assertSame([['value' => 'bread', 'label' => 'Bread'], ['value' => 'news', 'label' => 'News']], $fields['tags']['settings']['options']);
        $this->assertStringContainsString('"settings":{}', (string) $this->api('GET', 'models/posts')->getContent());

        // A key learns what it may do, and public models aren't added to its own.
        $this->assertSame([['orders', ['create']], ['posts', ['see_published']]], array_map(fn (array $model) => [$model['name'], $model['permissions']], $this->api('GET', 'models', key: $key)->json('data')));
    }

    /**
     * A page of 25 entries that all link to something costs as many reads as
     * a page with one.
     */
    private function answersCheaply(int $author, string $photo): void
    {
        foreach (range(1, 25) as $number) {
            $this->add($this->posts, ['title' => "Post {$number}", 'published' => 1, 'author' => $number % 2 ? $author : $this->add($this->authors, ['name' => "Author {$number}"]), 'cover' => $photo]);
        }

        $count = function (int $limit) {
            $queries = 0;
            $listening = true;
            DB::listen(function (QueryExecuted $query) use (&$queries, &$listening) {
                $queries += $listening ? 1 : 0;
            });
            $before = $this->selects();
            $page = $this->api('GET', "entries/posts?limit={$limit}")->assertOk();
            $listening = false;

            $this->assertCount($limit, $page->json('data'));
            $this->assertNotNull($page->json('data.0.fields.author.label'));
            $this->assertNotNull($page->json('data.0.fields.cover.url'));

            // Reading the counter is a query too, and not a SELECT.
            return ['laravel' => $queries, 'stardust' => $this->selects() - $before];
        };

        $count(2);
        $many = $count(25);
        $this->assertSame($count(2), $many);
        $this->assertLessThanOrEqual(24, array_sum($many), 'A page of 25 took '.json_encode($many).' queries.');
    }

    private function selects(): int
    {
        return (int) $this->stardust()->engine()->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    }

    /**
     * @return list<int>
     */
    private function ids(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('data'), 'id');
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    private function assertRefused(TestResponse $response, int $status, string $code, ?string $pointer = null, ?array $details = null): void
    {
        $response->assertStatus($status)->assertJsonPath('code', $code);

        if ($pointer !== null) {
            $response->assertJsonPath('pointer', $pointer);
        }

        if ($details !== null) {
            $response->assertJsonPath('details', $details);
        }
    }

    public function test_filters_sorting_and_paging()
    {
        $this->openBakery();
        $rows = [];

        foreach ([['Bagel', 3, '2026-12-01'], ['Baguette', 4.5, '2026-12-02'], ['Croissant', null, null], ['donut', 2, '2026-12-04'], ['Hidden', 1, '2026-12-05']] as [$title, $price, $day]) {
            $rows[$title] = $this->add($this->posts, ['title' => $title, 'price' => $price, 'event_day' => $day === null ? null : "{$day} 00:00:00", 'starts_at' => $day === null ? null : "{$day} 10:00:00", 'published' => $title === 'Hidden' ? 0 : 1]);
        }

        $names = array_flip($rows);
        $titles = fn (string $query) => array_map(fn (int $id) => $names[$id], $this->ids($this->api('GET', "entries/posts?{$query}")));

        $this->assertSame(['donut', 'Croissant', 'Baguette', 'Bagel'], $titles(''));
        $this->assertSame(['Bagel', 'Baguette', 'Croissant', 'donut'], $titles('sort=created_at'));
        $this->assertSame(['Croissant', 'donut', 'Bagel', 'Baguette'], $titles('sort=price'));
        $this->assertSame(['Baguette', 'Bagel', 'donut', 'Croissant'], $titles('sort=-price'));

        $this->assertSame(['donut'], $titles('filter[title]=DONUT'));
        $this->assertSame(['Baguette', 'Bagel'], $titles('filter[title][starts_with]=bag'));
        $this->assertSame(['Bagel'], $titles('filter[title][starts_with]=bag&filter[price][lt]=4'));
        $this->assertSame(['Croissant', 'Baguette'], $titles('filter[title][in][]=baguette&filter[title][in][]=croissant'));
        $this->assertSame(['donut', 'Bagel'], $titles('filter[price][not]=4.5'));
        $this->assertSame(['donut'], $titles('filter[price][not_in][]=4.5&filter[price][not_in][]=3'));
        $this->assertSame(['Croissant'], $titles('filter[price][empty]=true'));
        $this->assertSame(['donut', 'Baguette', 'Bagel'], $titles('filter[price][empty]=false'));
        $this->assertSame(['Bagel'], $titles('filter[event_day]=2026-12-01'));
        $this->assertSame(['donut', 'Baguette'], $titles('filter[starts_at][gt]=2026-12-01T17:00:00%2B07:00'));
        $this->assertSame([], $titles('filter[price]=1'));
        $this->assertSame([], $titles('filter[published]=false'));

        // Three pages of two, then the end. The size and the fields may change on the way.
        $first = $this->api('GET', 'entries/posts?sort=price&limit=2');
        $next = $first->json('next_cursor');
        $second = $this->api('GET', "entries/posts?sort=price&limit=1&fields=title&cursor={$next}");
        $this->assertSame([$rows['Bagel']], $this->ids($second));
        $last = $this->api('GET', 'entries/posts?sort=price&cursor='.$second->json('next_cursor'));
        $this->assertSame([$rows['Baguette']], $this->ids($last));
        $this->assertNull($last->json('next_cursor'));

        // A cursor of another list, a damaged one and one made by hand.
        $made = rtrim(strtr(base64_encode((string) json_encode(['p' => '1', 'q' => 'x'])), '+/', '-_'), '=');
        foreach (["sort=-price&cursor={$next}", "sort=price&filter[price][gt]=1&cursor={$next}", 'cursor=abc', "cursor={$made}"] as $query) {
            $this->assertRefused($this->api('GET', "entries/posts?{$query}"), 400, 'cursor_invalid', '/query/cursor');
        }

        foreach ([
            ['limit=500', 'query_invalid', '/query/limit', []],
            ['page=2', 'query_invalid', '/query/page', []],
            ['limit=1&limit=2', 'query_invalid', '/query/limit', []],
            ['fields=title,nothing', 'query_invalid', '/query/fields', []],
            ['filter[nothing]=1', 'filter_invalid', '/query/filter/nothing', ['reason' => 'unknown_field']],
            ['filter[body]=1', 'filter_invalid', '/query/filter/body', ['reason' => 'not_filterable']],
            ['filter[title][gte]=a', 'filter_invalid', '/query/filter/title/gte', ['reason' => 'operator']],
            ['filter[published][not]=true', 'filter_invalid', '/query/filter/published/not', ['reason' => 'operator']],
            ['filter[price][gte]=cheap', 'filter_invalid', '/query/filter/price/gte', ['reason' => 'value']],
            ['filter[starts_at][gt]=2026-12-01T17:00:00', 'filter_invalid', '/query/filter/starts_at/gt', ['reason' => 'value']],
            ['filter[title]=', 'filter_invalid', '/query/filter/title', ['reason' => 'value']],
            ['sort=nothing', 'sort_invalid', '/query/sort', ['reason' => 'unknown_field']],
            ['sort=tags', 'sort_invalid', '/query/sort', ['reason' => 'not_filterable']],
        ] as [$query, $code, $pointer, $details]) {
            $this->assertRefused($this->api('GET', "entries/posts?{$query}"), 400, $code, $pointer, $details);
        }

        $this->assertRefused($this->api('GET', 'entries/posts?'.http_build_query(['filter' => ['title' => ['in' => range(1, 101)]]])), 400, 'filter_invalid', '/query/filter/title/in', ['reason' => 'too_many']);
    }
}
