<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignedInPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_signed_in_page_is_not_stored_and_its_history_is_encrypted()
    {
        $response = $this->actingAs(User::factory()->create())->get('https://localhost/dashboard');

        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertTrue($response->viewData('page')['encryptHistory']);
    }

    public function test_history_is_encrypted_only_where_the_browser_can()
    {
        $this->actingAs(User::factory()->create());

        // Told to encrypt over plain HTTP, the browser would stop updating its history.
        $this->assertArrayNotHasKey('encryptHistory', $this->get('http://localhost/dashboard')->assertOk()->viewData('page'));

        // A proxy that ends HTTPS passes on what the browser sent.
        $proxied = $this->get('http://localhost/dashboard', ['Sec-Fetch-Site' => 'same-origin']);
        $this->assertTrue($proxied->viewData('page')['encryptHistory']);
    }

    public function test_the_login_page_after_signing_out_forgets_the_history()
    {
        $this->actingAs(User::factory()->create())->post(route('logout'))->assertRedirect(route('login'));

        $login = $this->get(route('login'))->assertOk();

        $this->assertTrue($login->viewData('page')['clearHistory']);
        $this->assertNotSame('no-store, private', $login->headers->get('Cache-Control'));
    }
}
