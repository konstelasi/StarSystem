<?php

namespace Tests\Feature\Api;

use App\Api\RateLimits;
use App\Api\Refusal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * What /api answers when something goes wrong before any of its own code has
 * a say, and the headers around every answer.
 */
class ApiErrorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unknown_address_gets_the_refusal_body_whatever_the_app_accepts()
    {
        foreach ([['GET', '/api'], ['GET', '/api/v1/nothing'], ['POST', '/api/v2/entries/posts'], ['DELETE', '/api/v1/a/b/c/d']] as [$method, $address]) {
            $response = $this->call($method, $address, server: ['HTTP_ACCEPT' => 'text/html']);

            $response->assertStatus(404)->assertExactJson([
                'code' => 'address_not_found',
                'message' => 'There is no such address in this version of the API.',
                'pointer' => null,
                'details' => [],
            ]);
            $this->assertStringContainsString('"details":{}', (string) $response->getContent());
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $response->assertHeader('Vary', 'Authorization, X-StarSystem-Preview')->assertHeader('Access-Control-Allow-Origin', '*');
            $this->assertSame([], $response->headers->getCookies());
        }
    }

    public function test_an_error_says_nothing_of_the_server()
    {
        config(['app.debug' => true]);
        Route::middleware('api')->get('/api/broken', fn () => throw new RuntimeException('SQLSTATE at /home/bakery/secret.php'));
        Route::middleware('api')->get('/api/full', fn () => throw new PostTooLargeException);
        Route::middleware('api')->get('/api/forbidden', fn () => abort(403, 'secret reason'));

        $broken = $this->get('/api/broken')->assertStatus(500)->assertJsonPath('code', 'server_error');
        $this->assertStringNotContainsString('bakery', (string) $broken->getContent());
        $this->assertSame(['code', 'message', 'pointer', 'details'], array_keys($broken->json()));

        $this->get('/api/full')->assertStatus(413)->assertJsonPath('code', 'request_too_large')->assertJsonPath('details.max_bytes', fn ($bytes) => is_int($bytes) && $bytes > 0);
        $this->assertStringNotContainsString('secret', (string) $this->get('/api/forbidden')->assertStatus(403)->getContent());
    }

    public function test_an_update_answers_with_a_refusal_that_says_when_to_ask_again()
    {
        $this->artisan('down', ['--retry' => 90]);

        try {
            $this->get('/api/v1/models')
                ->assertStatus(503)
                ->assertJsonPath('code', 'temporarily_unavailable')
                ->assertJsonPath('details.retry_after', 90)
                ->assertHeader('Retry-After', '90')
                ->assertHeader('Vary', 'Authorization, X-StarSystem-Preview');
        } finally {
            $this->artisan('up');
        }
    }

    public function test_a_page_on_another_domain_may_read_and_never_send_a_key()
    {
        $asked = $this->call('OPTIONS', '/api/v1/entries/posts', server: [
            'HTTP_ORIGIN' => 'https://shop.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
        ]);

        $asked->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Access-Control-Allow-Methods', 'GET, HEAD')
            ->assertHeader('Access-Control-Allow-Headers', 'If-None-Match, X-StarSystem-Preview');

        // An answer to a request that carried a key can't be read by a page.
        $this->get('/api/v1/nothing', ['Authorization' => 'Bearer ssk_x', 'Origin' => 'https://shop.example'])
            ->assertHeaderMissing('Access-Control-Allow-Origin');

        // The password a test site puts in front of everything is no key.
        $this->get('/api/v1/nothing', ['Authorization' => 'Basic dTpw'])->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_an_unchanged_answer_is_not_sent_again()
    {
        Route::middleware('api')->get('/api/same', fn () => response()->json(['data' => 1]));

        $first = $this->get('/api/same')->assertOk();
        $this->assertStringContainsString('max-age=60', (string) $first->headers->get('Cache-Control'));
        $this->assertStringContainsString('public', (string) $first->headers->get('Cache-Control'));
        $etag = (string) $first->headers->get('ETag');
        $this->assertNotSame('', $etag);

        $this->assertSame('', $this->get('/api/same', ['If-None-Match' => $etag])->assertStatus(304)->getContent());
        // As a server that compresses answers hands it on.
        $this->get('/api/same', ['If-None-Match' => 'W/'.substr($etag, 0, -1).'-gzip"'])->assertStatus(304);
        $this->get('/api/same', ['If-None-Match' => '"other"'])->assertOk();

        $keyed = $this->call('GET', '/api/v1/nothing', server: ['HTTP_AUTHORIZATION' => 'Bearer ssk_x']);
        $this->assertStringNotContainsString('public', (string) $keyed->headers->get('Cache-Control'));
    }

    public function test_requests_are_counted_by_the_minute()
    {
        config(['starsystem.api.requests_without_key' => 2, 'starsystem.api.requests_with_key' => 3]);
        $this->travelTo('2026-12-25 10:00:15');
        $limits = app(RateLimits::class);

        $this->assertSame(['limit' => 2, 'remaining' => 1, 'retry_after' => 45, 'allowed' => true], $limits->take(null, '10.0.0.1'));
        $this->assertTrue($limits->take(null, '10.0.0.1')['allowed']);
        $this->assertFalse($limits->take(null, '10.0.0.1')['allowed']);
        $this->assertTrue($limits->take(null, '10.0.0.2')['allowed']);
        $this->assertSame(2, $limits->take(7, '10.0.0.1')['remaining']);

        // Two addresses of one IPv6 network share a count.
        $limits->take(null, '2001:db8:1:1::1');
        $this->assertSame(0, $limits->take(null, '2001:db8:1:1:ffff::9')['remaining']);

        $this->travelTo('2026-12-25 10:01:01');
        $this->assertTrue($limits->take(null, '10.0.0.1')['allowed']);
    }

    public function test_counts_that_ran_out_leave_the_database()
    {
        config(['cache.default' => 'database']);
        $limits = new RateLimits(Cache::store('database'));
        $this->travelTo('2026-12-25 10:00:15');
        $limits->take(null, '10.0.0.1');
        Cache::store('database')->put('kept', 1, 3600);

        $this->travelTo('2026-12-25 10:01:01');
        $limits->take(null, '10.0.0.2');
        $limits->prune();

        $this->assertSame(2, DB::table('cache')->count());
        $this->assertSame(1, Cache::store('database')->get('kept'));
    }

    public function test_every_answer_tells_what_is_left_of_the_limit()
    {
        config(['starsystem.api.requests_without_key' => 2]);
        $this->travelTo('2026-12-25 10:00:15');

        $this->get('/api/v1/nothing')->assertNotFound()->assertHeader('X-RateLimit-Limit', '2')->assertHeader('X-RateLimit-Remaining', '1');

        // A key that doesn't work counts against the address it comes from.
        $this->get('/api/v1/nothing', ['Authorization' => 'Bearer ssk_wrong'])->assertUnauthorized()->assertJsonPath('code', 'key_invalid')->assertHeader('X-RateLimit-Remaining', '0');
        $this->get('/api/v1/nothing')->assertStatus(429)
            ->assertExactJson(['code' => 'rate_limited', 'message' => 'Too many requests. Try again in 45 seconds.', 'pointer' => null, 'details' => ['retry_after' => 45]])
            ->assertHeader('Retry-After', '45');
    }

    public function test_a_pointer_escapes_what_it_reserves()
    {
        $this->assertSame('/query/filter/a~1b~0c', Refusal::at('query', 'filter', 'a/b~c'));
    }
}
