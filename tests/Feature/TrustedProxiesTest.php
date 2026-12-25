<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Whose address a request is counted as, which every limit goes by.
 */
class TrustedProxiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_seen', fn (Request $request) => [$request->ip(), $request->getHost(), $request->getScheme()]);
    }

    public function test_nobody_is_trusted_until_a_proxy_is_named()
    {
        $this->assertSame([], config('trustedproxy.proxies'));
        $this->assertSame(['10.0.0.1', 'localhost', 'http'], $this->seen('http://localhost/_seen'));
        // Laravel on its own would trust every caller that claims a host such as this.
        $this->assertSame(['10.0.0.1', 'shop.on-forge.com', 'http'], $this->seen('http://shop.on-forge.com/_seen'));
    }

    public function test_a_named_proxy_gives_the_visitors_address_and_nothing_else()
    {
        config(['trustedproxy.proxies' => ['10.0.0.0/24']]);

        $this->assertSame(['203.0.113.9', 'localhost', 'http'], $this->seen('http://localhost/_seen'));
        $this->assertSame(['10.0.1.1', 'localhost', 'http'], $this->seen('http://localhost/_seen', from: '10.0.1.1'));
    }

    public function test_only_addresses_and_ranges_are_read_from_the_setting()
    {
        $before = $_SERVER['TRUSTED_PROXIES'] ?? null;
        $_SERVER['TRUSTED_PROXIES'] = ' 10.0.0.1, *, **, REMOTE_ADDR, 192.168.0.0/24, proxy.local, 2001:db8::/32,';

        try {
            $this->assertSame(['10.0.0.1', '192.168.0.0/24', '2001:db8::/32'], (require config_path('trustedproxy.php'))['proxies']);
        } finally {
            if ($before === null) {
                unset($_SERVER['TRUSTED_PROXIES']);
            } else {
                $_SERVER['TRUSTED_PROXIES'] = $before;
            }
        }
    }

    public function test_health_tells_the_install_owner_about_a_proxy_nobody_named()
    {
        $owner = User::factory()->installOwner()->create();
        $told = fn (User $as, array $headers = ['X-Forwarded-For' => '203.0.113.9']): ?string => $this->actingAs($as)
            ->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->get(route('admin.health'), $headers)
            ->assertOk()
            ->inertiaProps('unnamedProxy');

        $this->assertSame('10.0.0.1', $told($owner));
        $this->assertNull($told($owner, []));
        $this->assertNull($told(User::factory()->create()));

        config(['trustedproxy.proxies' => ['10.0.0.1']]);
        $this->assertNull($told($owner));
    }

    /**
     * A request that says it was sent on for 203.0.113.9, to another host over https.
     *
     * @return list<string>
     */
    private function seen(string $address, string $from = '10.0.0.1'): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $from])
            ->get($address, ['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Host' => 'forged.example', 'X-Forwarded-Proto' => 'https'])
            ->assertOk()
            ->json();
    }
}
