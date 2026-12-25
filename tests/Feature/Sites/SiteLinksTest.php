<?php

namespace Tests\Feature\Sites;

use App\Sites\SiteLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class SiteLinksTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    public function test_with_multisite_on_a_link_starts_at_the_sites_first_domain(): void
    {
        config(['app.url' => 'https://main.example:8443/cms', 'starsystem.multisite' => true]);
        $shop = $this->makeSite('shop.example.com');
        $shop->update(['domains' => ['shop.example.com', 'toko.example.com']]);
        $this->asSite($shop);

        $link = app(SiteLinks::class)->make(fn () => route('password.request'));

        $this->assertSame('https://shop.example.com:8443/cms/forgot-password', $link);
    }
}
