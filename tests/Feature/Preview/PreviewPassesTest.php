<?php

namespace Tests\Feature\Preview;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Api\Refusal;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Preview\PreviewAddress;
use App\Preview\PreviewPasses;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Sites\CurrentSite;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use SensitiveParameter;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * The preview code and token by themselves. None of this reads an entry, so
 * it needs no StarDust.
 */
class PreviewPassesTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    private const ADDRESS = 'https://www.example.com/preview';

    private SchemaModel $posts;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        $this->posts = $this->model('posts');
        app(PublicAccess::class)->put(new PublicModel($this->posts->id, null));
        app(PreviewAddress::class)->set(self::ADDRESS);
        $this->editor = $this->person([Ability::ENTRIES_VIEW]);
    }

    public function test_a_code_is_traded_once_and_within_two_minutes()
    {
        $this->freezeSecond();
        $code = $this->code();
        $pass = $this->passes()->trade($code);

        $this->assertStringStartsWith('spc_', $code);
        $this->assertStringStartsWith('spt_', $pass['token']);
        $this->assertSame([$this->posts->id, 7], [$pass['entry']->modelId, $pass['entry']->entryId]);
        $this->assertSame(now()->getTimestamp() + 3600, $pass['expires_at']->getTimestamp());
        $this->refused('preview_ended', fn () => $this->passes()->trade($code));

        // Two presses in the same second give two codes, and each works.
        [$one, $two] = [$this->code(), $this->code()];
        $this->assertNotSame($one, $two);
        $this->passes()->trade($one);
        $this->passes()->trade($two);

        [$inTime, $late] = [$this->code(), $this->code()];
        $this->travel(119)->seconds();
        $this->passes()->trade($inTime);
        $this->travel(2)->seconds();
        $this->refused('preview_ended', fn () => $this->passes()->trade($late));
    }

    public function test_a_token_is_read_for_an_hour()
    {
        $this->freezeSecond();
        $token = $this->freshToken();

        $this->travel(59)->minutes();
        $this->assertSame(7, $this->passes()->read($token)->entryId);
        $this->travel(2)->minutes();
        $this->refused('preview_ended', fn () => $this->passes()->read($token));
    }

    public function test_nothing_but_what_this_site_signed_is_taken()
    {
        $code = $this->code();
        $token = $this->freshToken();

        $this->refused('preview_invalid', fn () => $this->passes()->read($code));
        $this->refused('preview_invalid', fn () => $this->passes()->trade($token));
        $this->refused('preview_invalid', fn () => $this->passes()->read('spt_'.substr($code, 4)));
        $this->refused('preview_invalid', fn () => $this->passes()->trade('spc_'.substr($token, 4)));

        foreach (['', 'spt_', 'ssk_abc', "{$token}\n", " {$token}", $token.str_repeat('a', 300)] as $sent) {
            $this->refused('preview_invalid', fn () => $this->passes()->read($sent));
        }

        // Any one character changed, the entry and the end among them.
        for ($i = 0; $i < strlen($token); $i++) {
            $other = substr_replace($token, $token[$i] === '1' ? '2' : '1', $i, 1);
            $this->refused('preview_invalid', fn () => $this->passes()->read($other));
        }

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->refused('preview_invalid', fn () => $this->passes()->read($token));
    }

    public function test_another_site_takes_neither()
    {
        config(['starsystem.multisite' => true]);
        $code = $this->code();
        $token = $this->freshToken();

        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $this->asSite($other);
        app(PreviewAddress::class)->set(self::ADDRESS);

        $this->refused('preview_invalid', fn () => $this->passes()->trade($code));
        $this->refused('preview_invalid', fn () => $this->passes()->read($token));

        // Over HTTP too, on the other site's own domain.
        $this->trade($code, "http://{$other->domains[0]}")->assertStatus(401)->assertJsonPath('code', 'preview_invalid');
        $this->present($token, "http://{$other->domains[0]}")->assertStatus(401)->assertJsonPath('code', 'preview_invalid');

        // Neither try used the code up.
        $this->asSite($this->defaultSite());
        $this->passes()->trade($code);
    }

    public function test_changing_or_removing_the_address_ends_what_was_given_out()
    {
        $address = app(PreviewAddress::class);
        $code = $this->code();
        $token = $this->freshToken();
        $over = function () use ($code, $token) {
            $this->refused('preview_invalid', fn () => $this->passes()->trade($code));
            $this->refused('preview_invalid', fn () => $this->passes()->read($token));
        };

        $address->set('https://other.example/preview');
        $over();

        // Going back to the old address brings nothing back.
        $address->set(self::ADDRESS);
        $over();

        $code = $this->code();
        $token = $this->freshToken();
        $address->forget();
        $over();
        $address->set(self::ADDRESS);
        $over();
    }

    public function test_it_ends_when_the_person_or_the_model_no_longer_allows_it()
    {
        $membership = SiteUser::query()->where('user_id', $this->editor->id)->sole();
        $role = $membership->role_id;
        $code = $this->code();
        $token = $this->freshToken();
        $bodies = [];
        $ended = function () use ($code, $token, &$bodies) {
            app(SiteAccess::class)->forget();

            foreach ([fn () => $this->passes()->trade($code), fn () => $this->passes()->read($token)] as $ask) {
                $body = $this->refused('preview_ended', $ask)->body();
                $bodies[] = [$body['code'], $body['message']];
            }
        };

        $membership->forceFill(['suspended_at' => now()])->save();
        $ended();
        $membership->forceFill(['suspended_at' => null])->save();

        $membership->forceFill(['role_id' => $this->personRole([Ability::MEDIA_VIEW])])->save();
        $ended();
        $membership->forceFill(['role_id' => $role])->save();

        app(PublicAccess::class)->forget($this->posts->id);
        $ended();
        app(PublicAccess::class)->put(new PublicModel($this->posts->id, null));

        $this->editor->forceFill(['is_api_key' => true])->save();
        $ended();
        $this->editor->forceFill(['is_api_key' => false])->save();

        // A code that was refused was not used up.
        app(SiteAccess::class)->forget();
        $this->passes()->trade($code);

        $membership->delete();
        $code = $this->code();
        $ended();

        $this->editor->delete();
        $ended();

        $this->assertCount(1, array_unique($bodies, SORT_REGULAR));
    }

    public function test_of_two_requests_at_once_one_gets_the_token()
    {
        $this->useTheDatabaseCache();
        $code = $this->code();
        $beaten = false;

        // The other request writes its row after this one has looked and
        // found none.
        DB::listen(function ($query) use (&$beaten) {
            $key = (string) ($query->bindings[0] ?? '');

            if (! $beaten && str_starts_with($query->sql, 'select') && str_contains($key, 'preview-code:')) {
                $beaten = true;
                DB::table('cache')->insert(['key' => $key, 'value' => serialize(1), 'expiration' => time() + 120]);
            }
        });

        $this->refused('preview_ended', fn () => $this->passes()->trade($code));
        $this->assertTrue($beaten);
    }

    public function test_neither_is_stored_or_written_to_a_log()
    {
        $this->useTheDatabaseCache();
        ini_set('zend.exception_ignore_args', '0');
        $logged = [];
        Event::listen(function (MessageLogged $line) use (&$logged) {
            $logged[] = $line->message."\n".($line->context['exception'] ?? '');
        });

        $code = $this->code();
        $token = $this->trade($code)->assertOk()->json('data.token');
        $answers = [
            $this->trade($code)->assertStatus(401)->getContent(),
            $this->trade(substr($code, 0, -1))->assertStatus(401)->getContent(),
            $this->present(substr($token, 0, -1))->assertStatus(401)->getContent(),
            // A valid token on an address that isn't there reads nothing.
            $this->present($token)->assertNotFound()->getContent(),
        ];

        $this->assertNotEmpty(DB::table('cache')->where('key', 'like', '%preview-code:'.hash('sha256', $code))->get());
        $stored = '';

        foreach (Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false) as $table) {
            $stored .= json_encode(DB::table($table)->get(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        foreach ([$code, $token] as $pass) {
            $signature = Str::afterLast($pass, '.');
            $this->assertStringNotContainsString($signature, $stored);
            $this->assertStringNotContainsString($signature, implode('', $answers).implode('', $logged));
        }

        // Something that fails on the way is reported with its stack trace,
        // which must not hold what was sent. Each is made where it is thrown,
        // so the trace is the one of this request.
        $broken = Mockery::mock(Repository::class);
        $broken->shouldReceive('add')->andReturnUsing(fn () => throw new RuntimeException('The cache is down.'));
        $this->app->when(PreviewPasses::class)->needs(Repository::class)->give(fn () => $broken);
        // The route keeps the controller it made for the calls above.
        Route::getRoutes()->getByName('api.v1.preview')->flushController();
        $second = $this->code();
        $this->trade($second)->assertStatus(500)->assertJsonPath('code', 'server_error');

        $access = Mockery::mock(SiteAccess::class);
        $access->shouldReceive('allows')->andReturnUsing(fn () => throw new RuntimeException('The roles are gone.'));
        $this->app->when(PreviewPasses::class)->needs(SiteAccess::class)->give(fn () => $access);
        $this->present($token)->assertStatus(500);

        $lines = implode("\n", $logged);
        $this->assertStringContainsString('The cache is down.', $lines);
        $this->assertStringContainsString('The roles are gone.', $lines);
        $this->assertStringNotContainsString('spc_', $lines);
        $this->assertStringNotContainsString('spt_', $lines);
    }

    private function passes(): PreviewPasses
    {
        // A request before this may have set another site.
        return app(PreviewPasses::class);
    }

    private function code(): string
    {
        return $this->passes()->code($this->editor, $this->posts->id, 7);
    }

    private function freshToken(): string
    {
        return $this->passes()->trade($this->code())['token'];
    }

    private function trade(#[SensitiveParameter] string $code, string $origin = 'http://localhost'): TestResponse
    {
        return $this->postJson("{$origin}/api/v1/preview", ['preview_code' => $code]);
    }

    /**
     * Sends the token to an address that doesn't exist, which is enough to
     * have it read.
     */
    private function present(#[SensitiveParameter] string $token, string $origin = 'http://localhost'): TestResponse
    {
        return $this->getJson("{$origin}/api/v1/nothing", ['X-StarSystem-Preview' => $token]);
    }

    private function refused(string $reason, Closure $ask): Refusal
    {
        try {
            $ask();
        } catch (Refusal $refusal) {
            $this->assertSame([$reason, 401], [$refusal->reason, $refusal->status]);

            return $refusal;
        }

        $this->fail("Nothing was refused, where {$reason} was expected.");
    }

    /**
     * @param  list<string>  $abilities
     */
    private function personRole(array $abilities): int
    {
        $person = $this->person($abilities);

        return SiteUser::query()->where('user_id', $person->id)->sole()->role_id;
    }

    /**
     * The store a shared host runs on. Tests otherwise keep the cache in
     * memory.
     */
    private function useTheDatabaseCache(): void
    {
        config(['cache.default' => 'database']);
        $this->app->forgetInstance('cache.store');
        app(CurrentSite::class)->set($this->defaultSite());
    }
}
