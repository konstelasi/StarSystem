<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\AiApps\AiAppsSwitch;
use App\AiApps\Tools\SaveLog;
use App\Entries\EntryManager;
use App\Files\File;
use App\Models\AiAppSave;
use App\Models\User;
use App\Net\PinnedDownload;
use App\Net\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\SpeaksMcp;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Few and long, because a StarDust test costs a set-up and a drain however
 * small.
 */
class WritingToolsTest extends TestCase
{
    use FakeUploads, MakesApiContent, RefreshDatabase, SpeaksMcp, UsesStarDust;

    private const DRAFTS = [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE, Ability::ENTRIES_TRASH];

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        app(AiAppsSwitch::class)->set(true);
        $this->root = "https://{$this->site->domains[0]}";
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function use(string $token, string $tool, array $arguments = []): array
    {
        return $this->tool($token, $tool, $arguments, $this->root);
    }

    public function test_an_app_writes_drafts_and_a_person_decides()
    {
        $this->openBakery();
        $token = $this->keyFor([$this->posts->id => self::DRAFTS, $this->authors->id => self::DRAFTS, $this->orders->id => self::DRAFTS]);
        $friday = ['model' => 'posts', 'fields' => ['title' => 'Friday bread', 'body' => '<p>Open at five.</p>', 'price' => 4.5]];

        $made = $this->use($token, 'create_entry', $friday);
        $this->assertSame(['message', 'review_url', 'notice', 'site_content'], array_keys($made));
        $this->assertStringContainsString('until a person publishes it at the review_url', $made['message']);
        $id = $made['site_content']['id'];
        $this->assertSame([false, 1], [$made['site_content']['published'], $made['site_content']['version']]);
        $this->assertArrayNotHasKey('fields', $made['site_content']);
        $this->assertSame("{$this->root}/admin/models/{$this->posts->id}/entries/{$id}", $made['review_url']);

        // The connection broke, so the app sends it again, with the names in
        // another order.
        $again = $this->use($token, 'create_entry', ['fields' => array_reverse($friday['fields']), 'model' => 'posts']);
        $this->assertSame([true, $id], [$again['repeated'], $again['site_content']['id']]);
        $this->assertCount(1, $this->use($token, 'find_entries', ['model' => 'posts'])['site_content']);
        $this->travel(11)->minutes();
        $second = $this->use($token, 'create_entry', $friday);
        $this->assertArrayNotHasKey('repeated', $second);
        $this->assertNotSame($id, $second['site_content']['id']);

        // What the site checks is what the app hears, by its own argument.
        $this->assertToolRefused($this->use($token, 'create_entry', ['model' => 'posts', 'fields' => (object) []]), 'validation_failed', '/arguments/fields/title');
        $wrong = $this->use($token, 'create_entry', ['model' => 'posts', 'fields' => ['title' => 'x', 'price' => '4', 'colour' => 'red']]);
        $this->assertToolRefused($wrong, 'validation_failed', '/arguments/fields/price');
        $this->assertSame(['/arguments/fields/price', '/arguments/fields/colour'], array_column($wrong['details']['errors'], 'pointer'));
        $this->assertToolRefused($this->use($token, 'create_entry', ['model' => 'posts', 'fields' => ['title' => 'x', 'published' => true]]), 'request_malformed', '/arguments/fields/published');

        // Everything in this model is public, so making one is publishing.
        $this->assertToolRefused($this->use($token, 'create_entry', ['model' => 'authors', 'fields' => ['name' => 'Budi']]), 'permission_denied', '/arguments/model');
        $this->assertStringContainsString('not public', $this->use($token, 'create_entry', ['model' => 'orders', 'fields' => ['buyer' => 'Budi']])['message']);

        // Changing it, one field or one passage.
        $changed = $this->use($token, 'update_entry', ['model' => 'posts', 'id' => $id, 'version' => 1, 'fields' => ['price' => 5], 'replace' => [
            ['field' => 'body', 'find' => 'five', 'with' => 'six'], ['field' => 'body', 'find' => 'at six', 'with' => 'from six'],
        ]]);
        $this->assertSame([2, false], [$changed['site_content']['version'], $changed['site_content']['published']]);
        $fields = $this->use($token, 'read_entry', ['model' => 'posts', 'id' => $id])['site_content']['fields'];
        $this->assertSame(['Friday bread', '<p>Open from six.</p>', 5, false], [$fields['title'], $fields['body'], $fields['price'], $fields['published']]);

        $stale = $this->use($token, 'update_entry', ['model' => 'posts', 'id' => $id, 'version' => 1, 'fields' => ['price' => 6]]);
        $this->assertToolRefused($stale, 'version_conflict', '/arguments/version');
        $this->assertSame(['version' => 2], $stale['details']);

        $change = fn (array $with) => $this->use($token, 'update_entry', ['model' => 'posts', 'id' => $id, 'version' => 2, ...$with]);
        $this->assertToolRefused($change([]), 'request_malformed', '/arguments');
        $this->assertToolRefused($this->use($token, 'update_entry', ['model' => 'posts', 'id' => $id, 'fields' => ['price' => 6]]), 'request_malformed', '/arguments/version');
        $this->assertToolRefused($change(['fields' => ['published' => true]]), 'request_malformed', '/arguments/fields/published');

        foreach (['nowhere' => 0, 'p' => 3, '<' => 2] as $find => $times) {
            $refused = $change(['replace' => [['field' => 'title', 'find' => 'Friday', 'with' => 'Monday'], ['field' => 'body', 'find' => $find, 'with' => 'x']]]);
            $this->assertToolRefused($refused, 'validation_failed', '/arguments/replace/1/find');
            $this->assertSame($times, $refused['details']['times']);
        }

        $this->assertToolRefused($change(['fields' => ['title' => 'a'], 'replace' => [['field' => 'title', 'find' => 'Friday', 'with' => 'b']]]), 'request_malformed', '/arguments/replace/0/field');
        $this->assertToolRefused($change(['replace' => [['field' => 'price', 'find' => '5', 'with' => '6']]]), 'request_malformed', '/arguments/replace/0/field');
        $this->assertSame('Friday bread', $this->use($token, 'read_entry', ['model' => 'posts', 'id' => $id])['site_content']['fields']['title'], 'A refused change saves nothing of itself.');

        // Online it is out of the app's hands, except for the trash.
        app(EntryManager::class)->update($this->posts, $id, ['title' => 'Friday bread', 'body' => str_repeat('a', 20001), 'published' => 1]);
        $online = $this->use($token, 'update_entry', ['model' => 'posts', 'id' => $id, 'version' => 3, 'fields' => ['price' => 6]]);
        $this->assertToolRefused($online, 'permission_denied', '/arguments/id');
        $this->assertSame(['permission' => 'publish', 'review_url' => $made['review_url']], $online['details']);
        $this->assertToolRefused($this->use($token, 'update_entry', ['model' => 'posts', 'id' => $id, 'version' => 3, 'fields' => ['body' => 'short']]), 'request_malformed', '/arguments/fields/body');
        $this->assertToolRefused($this->use($token, 'set_published', ['model' => 'posts', 'id' => $id, 'version' => 3, 'published' => false]), 'permission_denied');
        $this->assertToolRefused($this->use($token, 'trash_entry', ['model' => 'posts', 'id' => $id, 'version' => 2]), 'version_conflict', '/arguments/version');
        $this->assertStringContainsString('trash', $this->use($token, 'trash_entry', ['model' => 'posts', 'id' => $id, 'version' => 3])['message']);
        $this->assertToolRefused($change(['version' => 3, 'fields' => ['price' => 6]]), 'entry_in_trash', '/arguments/id');

        // The key's page tells what was saved, and nothing that was refused.
        $key = AiAppSave::query()->firstOrFail()->key_id;
        $this->withoutVite()->actingAs(User::factory()->create(['is_install_owner' => true]))->withSession(['auth.password_confirmed_at' => time()])
            ->get("{$this->root}/admin/keys/{$key}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('saves', fn ($saves) => collect($saves)->pluck('tool')->all() === ['trash_entry', 'update_entry', 'create_entry', 'create_entry', 'create_entry'])
                ->where('saves.0.model.label', 'Posts')
                ->where('saves.0.entry', $id));

        $this->travel(91)->days();
        app(SaveLog::class)->prune();
        $this->assertSame(0, AiAppSave::query()->count());
    }

    public function test_an_app_that_may_publish_does_so_with_a_tool_of_its_own()
    {
        $this->openBakery();
        $own = $this->add($this->posts, ['title' => 'By a person', 'published' => 0]);
        $token = $this->keyFor([
            $this->posts->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE_OWN, Ability::ENTRIES_PUBLISH],
            $this->authors->id => [...self::DRAFTS, Ability::ENTRIES_PUBLISH],
            $this->orders->id => [...self::DRAFTS, Ability::ENTRIES_PUBLISH],
        ]);

        $made = $this->use($token, 'create_entry', ['model' => 'posts', 'fields' => ['title' => 'News']]);
        $id = $made['site_content']['id'];
        $this->assertStringContainsString('set_published', $made['message']);
        $this->assertFalse($made['site_content']['published'], 'A new entry is a draft whatever the key holds.');
        $this->assertFalse($this->use($token, 'create_entry', ['model' => 'posts', 'fields' => ['title' => 'Said to be a draft', 'published' => false]])['site_content']['published']);

        $online = $this->use($token, 'set_published', ['model' => 'posts', 'id' => $id, 'version' => 1, 'published' => true]);
        $this->assertSame([true, 2], [$online['site_content']['published'], $online['site_content']['version']]);
        $this->api('GET', "entries/posts/{$id}")->assertOk();
        $this->assertStringContainsString('visitors see the change now', $this->use($token, 'update_entry', ['model' => 'posts', 'id' => $id, 'version' => 2, 'fields' => ['title' => 'More news']])['message']);
        $this->assertToolRefused($this->use($token, 'set_published', ['model' => 'posts', 'id' => $id, 'version' => 2, 'published' => false]), 'version_conflict', '/arguments/version');
        $this->assertFalse($this->use($token, 'set_published', ['model' => 'posts', 'id' => $id, 'version' => 3, 'published' => false])['site_content']['published']);

        // An entry of somebody else, and models with no box to tick.
        $this->assertToolRefused($this->use($token, 'set_published', ['model' => 'posts', 'id' => $own, 'version' => 1, 'published' => true]), 'permission_denied', '/arguments/published');
        $this->assertStringContainsString('visitors can see it now', $this->use($token, 'create_entry', ['model' => 'authors', 'fields' => ['name' => 'Budi']])['message']);

        foreach (['authors', 'orders'] as $model) {
            $this->assertToolRefused($this->use($token, 'set_published', ['model' => $model, 'id' => 1, 'version' => 1, 'published' => true]), 'request_malformed', '/arguments/model');
        }
    }

    public function test_one_app_saves_only_so_often()
    {
        config(['starsystem.ai_apps.saves_per_minute' => 2, 'starsystem.ai_apps.saves_per_day' => 3]);
        $this->openBakery();
        $this->travelTo(now()->startOfMinute());
        $token = $this->keyFor([$this->orders->id => self::DRAFTS]);
        $save = fn (string $buyer) => $this->use($token, 'create_entry', ['model' => 'orders', 'fields' => ['buyer' => $buyer]]);

        $save('one');
        $this->assertToolRefused($this->use($token, 'create_entry', ['model' => 'orders', 'fields' => ['nothing' => 1]]), 'validation_failed', '/arguments/fields/nothing');
        $save('two');
        $refused = $save('three');
        $this->assertToolRefused($refused, 'rate_limited');
        $this->assertSame(['retry_after' => 60], $refused['details']);
        $this->assertTrue($save('two')['repeated'], 'A repeat saves nothing, so it is still answered.');

        $this->travel(61)->seconds();
        $save('three');
        $this->travel(61)->seconds();
        $refused = $save('four');
        $this->assertStringContainsString('3 times in 24 hours', $refused['message']);
        $this->assertSame(86400 - 122, $refused['details']['retry_after']);

        // Another app has its own count.
        $this->assertArrayHasKey('site_content', $this->use($this->keyFor([$this->orders->id => self::DRAFTS]), 'create_entry', ['model' => 'orders', 'fields' => ['buyer' => 'four']]));
    }

    public function test_a_file_comes_from_a_public_address_and_nowhere_else()
    {
        Storage::fake(config('starsystem.files.disk', 'local'));
        $this->app->instance(PinnedDownload::class, new PinnedDownload(new UrlGuard(fn (string $host) => match ($host) {
            'files.example.com' => ['93.184.216.34'],
            'inside.example.com' => ['10.0.0.5'],
            default => [],
        })));
        Http::preventStrayRequests();
        Http::fake([
            'https://files.example.com/bread.png' => fn () => Http::response($this->pngBytes()),
            'https://files.example.com/page.png' => fn () => Http::response('<?php echo 1;'),
            'https://files.example.com/away.png' => fn () => Http::response('', 302, ['Location' => 'https://inside.example.com/secret.png']),
        ]);
        $token = $this->keyFor([], [Ability::MEDIA_VIEW, Ability::MEDIA_UPLOAD]);
        $add = fn (string $address, array $with = []) => $this->use($token, 'add_file_from_address', ['address' => $address, ...$with]);

        $file = $add('https://files.example.com/bread.png', ['alt' => 'Bread'])['site_content'];
        $this->assertSame(['bread.png', 'image/png', 'Bread'], [$file['name'], $file['mime'], $file['alt']]);
        $again = $add('https://files.example.com/bread.png', ['alt' => 'Bread']);
        $this->assertSame([true, $file['id'], 1], [$again['repeated'], $again['site_content']['id'], File::query()->count()]);
        $this->assertSame('loaf.png', $add('https://files.example.com/bread.png', ['name' => 'loaf.png'])['site_content']['name']);
        Http::assertSent(fn ($request) => ! $request->hasHeader('Authorization') && ! $request->hasHeader('Cookie'));

        foreach (['http://files.example.com/bread.png', 'https://inside.example.com/a.png', 'https://127.0.0.1/a.png', 'https://files.example.com/away.png', 'https://files.example.com/page.png', 'file:///etc/passwd'] as $address) {
            $this->assertToolRefused($add($address), 'file_refused', '/arguments/address');
        }

        $this->assertSame(2, File::query()->count());

        // Tries count, so nobody can feel their way around with refusals.
        for ($n = 0; $n < 12; $n++) {
            $add("https://127.0.0.1/{$n}.png");
        }

        $this->assertToolRefused($add('https://files.example.com/bread.png', ['name' => 'last.png']), 'rate_limited');
    }
}
