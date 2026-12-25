<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrossSite;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

class MainDomainRedirectTest extends TestCase
{
    use CrossSite, RefreshDatabase, WithWebsiteModule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();

        $this->defaultSite()->update(['domains' => ['toko.example', 'www.toko.example']]);
    }

    public function test_a_public_page_at_another_listed_domain_moves_to_the_main_one()
    {
        $this->get('http://WWW.toko.example/news/a-post?after=abc')
            ->assertStatus(301)
            ->assertHeader('Location', 'http://toko.example/news/a-post?after=abc');

        $this->get('https://www.toko.example/')->assertHeader('Location', 'https://toko.example/');
        $this->get('http://www.toko.example:8080/about')->assertHeader('Location', 'http://toko.example:8080/about');
    }

    public function test_the_main_domain_and_an_unlisted_one_answer_where_they_are()
    {
        $this->get('http://toko.example/')->assertOk();
        $this->get('http://temporary.host.example/')->assertOk();
    }

    public function test_the_admin_and_sign_in_are_never_moved()
    {
        $this->get('http://www.toko.example/login')->assertOk();
        $this->get('http://www.toko.example/dashboard')->assertRedirect('http://www.toko.example/login');
        $this->get('http://www.toko.example/admin/no-such-page')->assertNotFound();
    }
}
