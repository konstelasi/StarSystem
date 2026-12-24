<?php

namespace Tests\Feature\AiApps;

use App\AiApps\AiAppsSwitch;
use App\AiApps\SignIn\ClientDocuments;
use App\AiApps\SignIn\ConnectRefused;
use App\Models\Site;
use App\Net\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class PublicDocumentsTest extends TestCase
{
    use CrossSite;
    use RefreshDatabase;

    private const DOCUMENTS = ['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/api/mcp', '/.well-known/oauth-authorization-server'];

    private function switchOn(Site $site): void
    {
        $this->asSite($site);
        app(AiAppsSwitch::class)->set(true);
    }

    public function test_they_do_not_exist_until_ai_apps_are_switched_on()
    {
        foreach (self::DOCUMENTS as $path) {
            $this->get("https://bakery.example{$path}")->assertNotFound();
        }

        $this->defaultSite()->update(['settings' => ['two_factor_roles' => [1]]]);
        $this->switchOn($this->defaultSite());

        foreach (self::DOCUMENTS as $path) {
            $this->get("https://bakery.example{$path}")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        }

        $this->assertSame([1], $this->defaultSite()->settings['two_factor_roles']);
    }

    public function test_they_name_the_domain_that_was_asked()
    {
        $this->defaultSite()->update(['name' => 'Bakery']);
        $this->switchOn($this->defaultSite());

        $this->get('https://bakery.example/.well-known/oauth-protected-resource/api/mcp')->assertExactJson([
            'resource' => 'https://bakery.example/api/mcp',
            'authorization_servers' => ['https://bakery.example'],
            'scopes_supported' => ['content'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Bakery',
        ]);

        $this->get('https://www.bakery.example/.well-known/oauth-authorization-server')->assertExactJson([
            'issuer' => 'https://www.bakery.example',
            'authorization_endpoint' => 'https://www.bakery.example/admin/connect',
            'token_endpoint' => 'https://www.bakery.example/api/mcp/token',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
            'scopes_supported' => ['content'],
        ]);
    }

    public function test_one_site_does_not_switch_on_another()
    {
        config(['starsystem.multisite' => true]);
        $this->switchOn($this->makeSite('one.example'));
        $this->makeSite('two.example');

        $this->get('https://one.example/.well-known/oauth-authorization-server')->assertOk();
        $this->get('https://two.example/.well-known/oauth-authorization-server')->assertNotFound();
        $this->get('https://nobody.example/.well-known/oauth-authorization-server')->assertNotFound();
    }

    public function test_an_apps_document_is_read_once_an_hour_and_never_from_inside()
    {
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host) => [$host === 'claude.ai' ? '93.184.216.34' : '10.0.0.5']));
        $id = 'https://claude.ai/oauth/client';
        $document = ['client_id' => $id, 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/back']];
        Http::fake([
            $id => fn () => Http::response($document),
            'https://claude.ai/moved' => Http::response('', 302, ['Location' => $id]),
            'https://claude.ai/long' => Http::response(str_repeat(' ', 30000)),
        ]);

        $this->assertSame('Claude', app(ClientDocuments::class)->get($id)->name);
        $this->assertSame('Claude', app(ClientDocuments::class)->get($id)->name);
        Http::assertSentCount(1);

        foreach (['https://claude.ai/moved', 'https://claude.ai/long', 'https://inside.example/client', 'http://claude.ai/oauth/client', 'claude'] as $bad) {
            try {
                app(ClientDocuments::class)->get($bad);
                $this->fail("{$bad} was accepted.");
            } catch (ConnectRefused) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'inside'));

        $this->travel(61)->minutes();
        app(ClientDocuments::class)->get($id);
        Http::assertSentCount(4);
    }
}
