<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Models\Activity;
use App\Models\Role;
use App\Models\Site;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The business details on the Website page and everywhere they show. The site has
 * no addresses, so nothing here needs StarDust.
 */
class BusinessDetailsTest extends TestCase
{
    use CrossSite, RefreshDatabase, WithWebsiteModule;

    private const FILLED = [
        'address' => "  Jl. Kaliurang 5 \r\n\r\n Yogyakarta ",
        'phone' => '+62 (0) 274 123-456',
        'email' => 'halo@toko.test',
        'hours' => "Monday to Friday, 8 to 17\nSaturday, 8 to 12",
        'links' => "https://www.instagram.com/toko\n\nfacebook.com/toko",
    ];

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
        $this->site = $this->defaultSite();
        $this->asSite($this->site);
    }

    public function test_the_details_show_in_the_footer_the_structured_data_and_llms_txt()
    {
        $this->save(self::FILLED)->assertSessionHasNoErrors();

        $this->actingAs($this->memberAs(Role::ADMINISTRATOR))
            ->get('/admin/pages/frontend/site')
            ->assertInertia(fn (Assert $page) => $page
                ->where('props.business.address', "Jl. Kaliurang 5\nYogyakarta")
                ->where('props.business.links', "https://www.instagram.com/toko\nhttps://facebook.com/toko"));

        $html = (string) $this->get('/')->assertOk()->getContent();

        foreach ([
            '<address class="contact">',
            "<p class=\"multiline\">Jl. Kaliurang 5\nYogyakarta</p>",
            '<a href="tel:+62274123456">+62 (0) 274 123-456</a>',
            '<a href="mailto:halo@toko.test">halo@toko.test</a>',
            "Monday to Friday, 8 to 17\nSaturday, 8 to 12",
            '<a href="https://www.instagram.com/toko" rel="me">instagram.com</a>',
        ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

        $business = $this->graph($html)[1];
        $this->assertSame('LocalBusiness', $business['@type']);
        $this->assertSame($this->site->name, $business['name']);
        $this->assertSame('Jl. Kaliurang 5, Yogyakarta', $business['address']);
        $this->assertSame('+62 (0) 274 123-456', $business['telephone']);
        $this->assertSame('halo@toko.test', $business['email']);
        $this->assertSame(['https://www.instagram.com/toko', 'https://facebook.com/toko'], $business['sameAs']);
        $this->assertArrayNotHasKey('openingHours', $business);

        $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();
        $this->assertStringContainsString("- Address: Jl. Kaliurang 5, Yogyakarta\n- Phone: +62 (0) 274 123-456\n- Email: halo@toko.test\n- Opening hours: Monday to Friday, 8 to 17, Saturday, 8 to 12\n- [instagram.com](https://www.instagram.com/toko)", $llms);

        $logged = Activity::query()->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('Kaliurang', (string) json_encode($logged->toArray()));
    }

    public function test_llms_txt_names_the_details_in_the_language_of_the_site()
    {
        $this->site->update(['locale' => 'id']);
        $this->save(self::FILLED)->assertSessionHasNoErrors();

        $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();

        $this->assertStringContainsString("- Alamat: Jl. Kaliurang 5, Yogyakarta\n- Telepon: +62 (0) 274 123-456\n- Email: halo@toko.test\n- Jam buka: Monday", $llms);
    }

    public function test_a_site_that_fills_in_nothing_says_nothing_more()
    {
        $html = (string) $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('<address', $html);
        $this->assertCount(1, $this->graph($html));
        $this->assertSame("# {$this->site->name}\n", $this->get('/llms.txt')->getContent());
    }

    public function test_without_an_address_it_is_an_organization_and_what_can_not_be_dialled_stays_text()
    {
        $this->save(['phone' => 'Ask for Budi <b>', 'email' => 'halo at toko', 'hours' => '<script>x</script>'])->assertSessionHasNoErrors();

        $html = (string) $this->get('/')->getContent();

        $this->assertStringContainsString('<p>Ask for Budi &lt;b&gt;</p>', $html);
        $this->assertStringContainsString('<p>halo at toko</p>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('href="tel:', $html);
        $this->assertStringNotContainsString('href="mailto:', $html);
        // Nothing of it is a fact a search engine can use.
        $this->assertCount(1, $this->graph($html));

        $this->save(['email' => 'halo@toko.test']);
        $this->assertSame('Organization', $this->graph((string) $this->get('/')->getContent())[1]['@type']);
    }

    public function test_a_link_that_is_not_a_web_address_is_refused()
    {
        foreach (['javascript://alert(1)', 'not a link', 'mailto:a@b.test', str_repeat("a.test\n", 9)] as $links) {
            $this->save(['links' => $links])->assertSessionHasErrors('business.links');
        }

        $this->save(['address' => str_repeat('a', 301)])->assertSessionHasErrors('business.address');
    }

    private function memberAs(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    /**
     * @param  array<string, string>  $business
     */
    private function save(array $business)
    {
        return $this->actingAs($this->memberAs(Role::ADMINISTRATOR))
            ->put(route('frontend.site.update'), ['theme' => '', 'routes' => [], 'business' => $business]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function graph(string $html): array
    {
        $this->assertSame(1, preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $found));

        return json_decode($found[1], true, flags: JSON_THROW_ON_ERROR)['@graph'];
    }
}
