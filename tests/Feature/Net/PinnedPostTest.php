<?php

namespace Tests\Feature\Net;

use App\Net\FetchRefused;
use App\Net\PinnedPost;
use App\Net\UrlGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PinnedPostTest extends TestCase
{
    private function sender(): PinnedPost
    {
        return new PinnedPost(new UrlGuard(fn (string $host) => [$host === 'hooks.example' ? '93.184.216.34' : '10.0.0.5']));
    }

    public function test_it_sends_the_body_and_answers_with_the_status(): void
    {
        Http::fake(['*' => Http::response('', 204)]);

        $this->assertSame(204, $this->sender()->send('https://hooks.example/build', '{"a":1}', ['X-Test' => 'yes']));

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->body() === '{"a":1}'
            && $request->hasHeader('X-Test', 'yes')
            && $request->hasHeader('Content-Type', 'application/json')
            // Node's server answers 417 to an empty one.
            && ! $request->hasHeader('Expect'));
    }

    public function test_a_redirect_is_answered_and_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://inner.example/'])]);

        $this->assertSame(302, $this->sender()->send('https://hooks.example/build', '{}', []));

        Http::assertSentCount(1);
    }

    public function test_nothing_is_sent_to_a_private_or_plain_address(): void
    {
        Http::fake();

        foreach (['https://inner.example/', 'https://127.0.0.1/', 'https://[::1]/', 'http://hooks.example/', 'https://hooks.example:8443/', 'https://user:pass@hooks.example/'] as $url) {
            try {
                $this->sender()->send($url, '{}', []);
                $this->fail("{$url} was sent to.");
            } catch (FetchRefused) {
            }
        }

        Http::assertNothingSent();
    }
}
