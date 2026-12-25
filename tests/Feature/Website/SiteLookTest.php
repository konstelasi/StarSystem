<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Files\FileStore;
use App\Models\Role;
use App\Models\Site;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Frontend\BrandColor;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The logo and the main color on the Website page, and what the default theme
 * makes of them. The site has no addresses, so nothing here needs StarDust.
 */
class SiteLookTest extends TestCase
{
    use CrossSite, FakeUploads, RefreshDatabase, WithWebsiteModule;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('files');
        $this->loadWebsiteModule();
        $this->site = $this->defaultSite();
        $this->asSite($this->site);
    }

    public function test_the_logo_and_color_reach_the_page_and_a_trashed_logo_gives_the_name_back()
    {
        $plain = (string) $this->get('/')->getContent();
        $this->assertStringNotContainsString('<style>', $plain);
        $this->assertStringNotContainsString('<img', $plain);

        $logo = app(FileStore::class)->store($this->png('logo.png'), '');
        $this->save(['logo' => $logo->uuid, 'color' => '#FFD400'])->assertSessionHasNoErrors();

        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<img class="site-logo" src="[^"]*'.$logo->uuid.'[^"]*" alt="'.preg_quote(e($this->site->name), '~').'"~', $html);
        $this->assertStringContainsString('"logo":"', $html);
        $this->assertStringContainsString('"@type":"Organization"', $html);
        // The yellow can't be read on the light page and can on the dark one.
        $color = BrandColor::from('#ffd400');
        $this->assertNotNull($color);
        $this->assertStringContainsString(':root { --link: '.$color->on('#ffffff').'; }', $html);
        $this->assertStringContainsString(':root { --link: #ffd400; }', $html);

        $logo->delete();

        $html = (string) $this->get('/')->getContent();
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString($this->site->name, $html);
        // The page can still be saved with the trashed file chosen.
        $this->save(['logo' => $logo->uuid, 'color' => ''])->assertSessionHasNoErrors();
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR))
            ->get('/admin/pages/frontend/site')
            ->assertInertia(fn (Assert $page) => $page
                ->where('props.logo', $logo->uuid)
                ->where('props.logo_url', null)
                ->where('props.color', null));
    }

    public function test_only_a_picture_of_this_site_and_a_six_digit_color_are_taken()
    {
        $pdf = app(FileStore::class)->store($this->pdf(), '');
        $this->asSite($this->makeSite('other.test'));
        $theirs = app(FileStore::class)->store($this->png(), '');
        $this->asSite($this->site);

        foreach ([$pdf->uuid, $theirs->uuid, 'not-an-id'] as $logo) {
            $this->save(['logo' => $logo])->assertSessionHasErrors('logo');
        }

        foreach (['red', '#fff', '#12345g', '#000000;} body{display:none'] as $color) {
            $this->save(['color' => $color])->assertSessionHasErrors('color');
        }
    }

    public function test_the_shade_used_for_text_can_be_read_on_either_background()
    {
        foreach (['#ffffff', '#000000', '#ffd400', '#0b5c6b', '#7cc4d1', '#777777', '#ff0000', '#0000ff', '#fbfaf7', '#161615'] as $hex) {
            foreach (['#fbfaf7', '#161615', '#808080'] as $background) {
                $shade = BrandColor::from($hex)?->on($background) ?? '';

                $this->assertGreaterThanOrEqual(4.5, BrandColor::contrast($shade, $background), "{$hex} on {$background}");
            }
        }

        $this->assertSame(21.0, round(BrandColor::contrast('#000000', '#ffffff'), 2));
        // One that already stands out is left as chosen.
        $this->assertSame('#0b5c6b', BrandColor::from('#0B5C6B')?->on('#fbfaf7'));
        $this->assertNull(BrandColor::from('#0b5c6b}'));
    }

    private function memberAs(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    /**
     * @param  array<string, string>  $look
     */
    private function save(array $look)
    {
        return $this->actingAs($this->memberAs(Role::ADMINISTRATOR))
            ->put(route('frontend.site.update'), ['theme' => '', 'routes' => [], ...$look]);
    }
}
