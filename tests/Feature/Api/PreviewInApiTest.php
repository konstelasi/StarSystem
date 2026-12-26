<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\AiApps\AiAppsSwitch;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\Preview\PreviewAddress;
use App\Preview\PreviewPasses;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * A draft as an outside website reads it with a preview token. One scenario,
 * because a StarDust test costs set-up and a drain however small.
 */
class PreviewInApiTest extends TestCase
{
    use MakesApiContent, RefreshDatabase, UsesStarDust;

    private const HEADER = 'X-StarSystem-Preview';

    public function test_a_token_reads_one_draft_and_changes_nothing()
    {
        $this->openBakery();
        $pages = $this->contentModel('pages', [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', required: true),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'story', 'Story', 'relation', ['target' => ['model' => $this->posts->id, 'label_field' => $this->fieldId($this->posts, 'title')]]),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'blocks', ['allowed' => ['text'], 'max' => 5]),
        ]);
        $this->drain();
        app(PublicAccess::class)->put(new PublicModel($pages->id, $this->fieldId($pages, 'published')));

        $story = $this->add($this->posts, ['title' => 'Cinnamon secret', 'published' => 0]);
        $text = fn (string $id, string $words) => ['id' => $id, 'type' => 'text', 'data' => ['body' => "<p>{$words}</p>"]];
        $draft = $this->add($pages, ['title' => 'Opening soon', 'published' => 0, 'story' => $story, 'body' => [
            $text('open0001', 'We open in May.'), [...$text('away0001', 'Marzipan week.'), 'hidden' => true],
        ]]);
        $other = $this->add($pages, ['title' => 'Other draft', 'published' => 0]);
        $about = $this->add($pages, ['title' => 'About', 'published' => 1]);

        app(PreviewAddress::class)->set('https://www.example.com/preview');
        $editor = User::factory()->create();
        SiteUser::query()->where('user_id', $editor->id)->update(['role_id' => Role::builtIn(Role::EDITOR)->id]);
        app(SiteAccess::class)->forget();
        $code = app(PreviewPasses::class)->code($editor, $pages->id, $draft);

        $traded = $this->api('POST', 'preview', ['preview_code' => $code])->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('data.model', 'pages')
            ->assertJsonPath('data.id', $draft);
        $this->assertStringContainsString('no-store', (string) $traded->headers->get('Cache-Control'));
        $this->assertSame(['token', 'expires_at', 'model', 'id'], array_keys($traded->json('data')));
        $this->assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $traded->json('data.expires_at'));
        $token = $traded->json('data.token');

        $entry = "entries/pages/{$draft}";
        $read = fn (string $address = '', array $headers = []) => $this->api('GET', $address === '' ? $entry : $address, headers: [self::HEADER => $token, ...$headers]);

        $this->api('GET', $entry)->assertNotFound()->assertJsonPath('code', 'entry_not_found');

        $shown = $read()->assertOk()
            ->assertJsonPath('data.published', false)
            ->assertJsonPath('data.fields.title', 'Opening soon')
            ->assertJsonPath('data.fields.story', ['id' => $story, 'label' => null])
            ->assertJsonPath('data.fields.body.0.data.body', '<p>We open in May.</p>')
            ->assertJsonCount(1, 'data.fields.body');
        $this->assertStringNotContainsString('Marzipan', (string) $shown->getContent());
        $this->assertStringNotContainsString('Cinnamon', (string) $shown->getContent());
        $this->keptByNobody($shown);

        // Everything else is as for a caller without a key.
        $read("entries/pages/{$other}")->assertNotFound();
        $read("entries/posts/{$story}")->assertNotFound();
        $this->assertSame([$about], array_column($read('entries/pages')->assertOk()->json('data'), 'id'));
        $this->keptByNobody($read("entries/pages/{$about}")->assertOk()->assertJsonPath('data.published', true));
        $read('models/orders')->assertNotFound();

        // It writes nothing.
        foreach ([['PATCH', $entry, ['fields' => ['title' => 'Changed']]], ['POST', 'entries/pages', ['fields' => ['title' => 'New']]], ['POST', "{$entry}/trash", null], ['DELETE', $entry, null]] as [$method, $address, $body]) {
            $this->api($method, $address, $body, headers: [self::HEADER => $token])->assertStatus(401)->assertJsonPath('code', 'key_required');
        }

        // Sent the wrong way.
        $key = $this->keyFor([$pages->id => [Ability::ENTRIES_VIEW]]);
        $this->api('GET', $entry, key: $key, headers: [self::HEADER => $token])
            ->assertStatus(400)->assertJsonPath('code', 'request_malformed')->assertJsonPath('pointer', '/header/'.self::HEADER)
            ->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->api('GET', "{$entry}?preview_token={$token}")->assertStatus(400)->assertJsonPath('code', 'query_invalid');
        $this->api('POST', "preview?preview_code={$code}")->assertStatus(400)->assertJsonPath('pointer', '/query/preview_code');
        $this->api('POST', 'preview', ['preview_token' => $token])->assertStatus(400)->assertJsonPath('pointer', '/body/preview_token');
        $this->api('POST', 'preview', [])->assertStatus(400);
        $this->api('POST', 'preview', ['preview_code' => 5])->assertStatus(422)->assertJsonPath('pointer', '/body/preview_code')->assertJsonPath('message', 'Send the preview code as text.');
        $this->api('POST', 'preview', ['preview_code' => $code])
            ->assertStatus(401)->assertJsonPath('code', 'preview_ended')->assertJsonPath('pointer', '/body/preview_code')->assertHeader('WWW-Authenticate', 'Bearer');
        $this->api('GET', 'preview')->assertStatus(405);
        $this->api('GET', $entry, headers: [self::HEADER => ''])
            ->assertStatus(401)->assertJsonPath('code', 'preview_invalid')->assertJsonPath('pointer', '/header/'.self::HEADER);
        // It never falls back to what anyone may read.
        $this->api('GET', "entries/pages/{$about}", headers: [self::HEADER => "{$token}x"])->assertStatus(401);

        $this->aPageMayAsk($entry);

        app(AiAppsSwitch::class)->set(true);
        $this->call('POST', "https://{$this->site->domains[0]}/api/mcp", server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_STARSYSTEM_PREVIEW' => $token], content: '{}')
            ->assertStatus(401);

        // The token holds no values, so it reads what was saved last.
        $entries = app(EntryManager::class);
        $entries->update($pages, $draft, ['title' => 'Opening on Monday']);
        $read()->assertOk()->assertJsonPath('data.fields.title', 'Opening on Monday');

        $entries->trash($pages, $entries->get($pages, $draft));
        $read()->assertNotFound()->assertJsonPath('code', 'entry_not_found');

        app(PublicAccess::class)->forget($pages->id);
        $read()->assertStatus(401)->assertJsonPath('code', 'preview_ended')->assertJsonPath('pointer', '/header/'.self::HEADER);
    }

    private function keptByNobody(TestResponse $response): void
    {
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertFalse($response->headers->has('ETag'));
        $response->assertHeader('Vary', 'Authorization, X-StarSystem-Preview')
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Access-Control-Expose-Headers', 'ETag, Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining');
    }

    /**
     * What a browser asks before a page on another domain sends the token.
     */
    private function aPageMayAsk(string $entry): void
    {
        foreach (['preview' => ['POST', 'Content-Type'], $entry => ['GET, HEAD', 'If-None-Match, X-StarSystem-Preview'], 'preview/more' => ['GET, HEAD', 'If-None-Match, X-StarSystem-Preview']] as $address => [$methods, $headers]) {
            $this->api('OPTIONS', $address)->assertNoContent()
                ->assertHeader('Access-Control-Allow-Origin', '*')
                ->assertHeader('Access-Control-Allow-Methods', $methods)
                ->assertHeader('Access-Control-Allow-Headers', $headers)
                ->assertHeader('Vary', 'Authorization, X-StarSystem-Preview');
        }
    }
}
