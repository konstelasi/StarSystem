<?php

namespace Tests\Feature\Webhooks;

use App\Models\SchemaModel;
use App\Models\Site;
use App\Models\Webhook;
use App\Models\WebhookCall;
use App\Net\UrlGuard;
use App\Sites\CurrentSite;
use App\StarDust\TickPause;
use App\Webhooks\ChangeLog;
use App\Webhooks\WebhookSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookSenderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CurrentSite::class)->set(Site::create(['name' => 'Bakery', 'domains' => ['bakery.test']]));
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host) => [$host === 'inner.example' ? '10.0.0.5' : '93.184.216.34']));
    }

    private function webhook(string $url = 'https://hooks.example/build/abc'): Webhook
    {
        return Webhook::create(['name' => 'Build', 'url' => $url, 'host' => 'hooks.example', 'secret' => 'whsec_test']);
    }

    private function waiting(Webhook $webhook, int $entry = 1): WebhookCall
    {
        return $webhook->calls()->create([
            'changed' => [['model' => 'posts', 'entry' => $entry, 'change' => 'updated', 'public' => true]],
            'next_at' => now(),
        ]);
    }

    private function send(): void
    {
        app(WebhookSender::class)->sendDue(5);
    }

    public function test_a_call_is_signed_and_dropped_once_it_got_through(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $webhook = $this->webhook();
        $this->waiting($webhook);

        $this->send();

        Http::assertSent(function (Request $request) {
            [$time, $code] = explode(',v1=', substr($request->header('X-StarSystem-Signature')[0], 2));
            $body = json_decode($request->body(), true);

            return $request->url() === 'https://hooks.example/build/abc'
                && hash_equals(hash_hmac('sha256', "{$time}.{$request->body()}", 'whsec_test'), $code)
                && $request->hasHeader('X-StarSystem-Event', 'content.changed')
                && $body['event'] === 'content.changed'
                && $body['changes'] === [['model' => 'posts', 'entry' => 1, 'change' => 'updated', 'public' => true]]
                && $body['more'] === false;
        });
        $this->assertSame(0, WebhookCall::query()->count());
        $this->assertSame(200, $webhook->refresh()->last_status);
        $this->assertNull($webhook->last_error);
    }

    public function test_a_failing_address_is_tried_later_and_given_up_on(): void
    {
        $this->freezeTime();
        Http::fake(['*' => Http::response('', 500)]);
        $webhook = $this->webhook();
        $this->waiting($webhook);

        foreach ([1, 5, 30, 120, 720] as $tries => $minutes) {
            $this->send();
            $call = WebhookCall::query()->sole();
            $this->assertSame($tries + 1, $call->attempts);
            $this->assertSame(now()->addMinutes($minutes)->getTimestamp(), $call->next_at->getTimestamp());

            // Not before its time.
            $this->send();
            Http::assertSentCount($tries + 1);

            $this->travel($minutes)->minutes();
        }

        $this->send();

        Http::assertSentCount(WebhookSender::TRIES);
        $this->assertSame(0, WebhookCall::query()->count());
        $this->assertTrue($webhook->refresh()->given_up);
        $this->assertSame('It answered 500.', $webhook->last_error);
    }

    public function test_what_changed_during_a_failed_call_waits_with_it(): void
    {
        $webhook = $this->webhook();
        $this->waiting($webhook, 1);

        Http::fake(function () use ($webhook) {
            // A save that lands while the call is on its way makes its own row.
            if (WebhookCall::query()->count() === 1) {
                $this->waiting($webhook, 2)->update(['next_at' => now()->addHour()]);
            }

            return Http::response('', 500);
        });

        $this->send();

        $this->assertSame(500, $webhook->refresh()->last_status, (string) $webhook->last_error);
        $this->assertSame([1, 2], array_column(WebhookCall::query()->sole()->changed, 'entry'));
    }

    public function test_news_is_not_held_up_by_an_old_failure(): void
    {
        $this->freezeTime();
        $webhook = $this->webhook();
        $this->waiting($webhook)->update(['attempts' => 5, 'next_at' => now()->addHours(12)]);

        $posts = (new SchemaModel)->forceFill(['tenant_id' => app(CurrentSite::class)->get()->id, 'slug' => 'pages']);
        app(ChangeLog::class)->publicAccess($posts, true);
        app(ChangeLog::class)->flush();

        $call = WebhookCall::query()->sole();
        $this->assertSame(3, $call->attempts);
        $this->assertSame(now()->addMinutes(5)->getTimestamp(), $call->next_at->getTimestamp());
    }

    public function test_a_test_call_that_gets_through_sends_what_waits(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $webhook = $this->webhook();
        $this->waiting($webhook)->update(['attempts' => 5, 'next_at' => now()->addHours(12)]);

        app(WebhookSender::class)->test($webhook);

        Http::assertSentCount(2);
        $this->assertSame(0, WebhookCall::query()->count());
    }

    public function test_a_redirect_is_a_failure(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://inner.example/'])]);
        $webhook = $this->webhook();
        $this->waiting($webhook);

        $this->send();

        Http::assertSentCount(1);
        $this->assertSame(302, $webhook->refresh()->last_status);
        $this->assertNotNull($webhook->last_error);
    }

    public function test_an_address_that_turned_private_gets_nothing(): void
    {
        Http::fake();
        $webhook = $this->webhook('https://inner.example/build');
        $this->waiting($webhook);

        $this->send();

        Http::assertNothingSent();
        $this->assertNull($webhook->refresh()->last_status);
        $this->assertStringContainsString('private or local', (string) $webhook->last_error);
        $this->assertSame(1, WebhookCall::query()->sole()->attempts);
    }

    public function test_nothing_goes_out_while_switched_off_or_during_an_update(): void
    {
        Http::fake();
        $webhook = $this->webhook();
        $this->waiting($webhook);

        app(TickPause::class)->pause('update');
        try {
            $this->send();
            $this->assertSame(1, WebhookCall::query()->count());
        } finally {
            app(TickPause::class)->resume();
        }

        $webhook->update(['active' => false]);
        $this->send();

        Http::assertNothingSent();
        $this->assertSame(0, WebhookCall::query()->count());
    }
}
