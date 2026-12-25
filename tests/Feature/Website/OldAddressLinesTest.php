<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\Role;
use App\Models\Site;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Frontend\OldAddresses;
use Tests\Concerns\CrossSite;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The lines an owner writes for old addresses: how one is read, and which
 * are refused. Nothing here needs StarDust.
 */
class OldAddressLinesTest extends TestCase
{
    use CrossSite, RefreshDatabase, WithWebsiteModule;

    private OldAddresses $addresses;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();

        $site = Site::query()->findOrFail(config()->integer('starsystem.default_site'));
        $site->update(['domains' => ['bakery.test', 'old.bakery.test']]);
        $this->asSite($site);
        $this->addresses = app(OldAddresses::class);
    }

    public function test_an_address_is_kept_without_query_slashes_or_capitals()
    {
        $this->assertSame('2024/05/our story', $this->addresses->tidy('/2024/05/Our%20Story/?p=12'));
        $this->assertSame('café', $this->addresses->tidy('/CAF%C3%89'));
        $this->assertSame('', $this->addresses->tidy('/'));
        $this->assertSame('', $this->addresses->tidy('/%FF'));
    }

    public function test_lines_that_work_are_taken()
    {
        $this->assertSame([], $this->addresses->problems(implode("\n", [
            '/our-story.html /about',
            '',
            "  /shop\thttps://shop.example.com/a?b=1  ",
            '/2024 /',
            '/index.php/menu /menu',
            '/elsewhere https://elsewhere.test/shop',
        ])));
        $this->assertSame([], $this->addresses->problems(''));
    }

    public function test_a_line_that_cant_work_is_named_with_its_reason()
    {
        $refused = [
            '/only-one' => 'write an old address and a new one',
            'old /new' => 'write an old address and a new one',
            '/a /b /c' => 'write an old address and a new one',
            '/?p=12 /new' => "can't have ? or #",
            '/ /new' => "the home page can't be sent",
            '/%00 /new' => "characters that can't be used",
            '/'.str_repeat('a', 192).' /new' => 'longer than 191',
            '/admin/old /new' => 'keeps addresses that start with /admin',
            '/a //evil.test' => 'write the new address as /page',
            '/a /\\evil.test' => 'write the new address as /page',
            '/a http://shop.example.com' => 'write the new address as /page',
            '/a https://' => 'write the new address as /page',
            '/a javascript:alert(1)' => 'write the new address as /page',
            '/a evil.test' => 'write the new address as /page',
            '/a /b/%2e%2E/a' => 'write the new address as /page',
            '/a /'.str_repeat('b', 500) => 'longer than 500',
        ];

        foreach ($refused as $line => $reason) {
            $problems = $this->addresses->problems("/fine /new\n{$line}");

            $this->assertCount(1, $problems, $line);
            $this->assertStringStartsWith('Line 2: ', $problems[0], $line);
            $this->assertStringContainsString($reason, $problems[0], $line);
        }

        $this->assertSame(['Line 2: /A/ is on line 1 already.'], $this->addresses->problems("/a /x\n/A/ /y"));
        $this->assertSame(['Write at most 500 old addresses.'], $this->addresses->problems(implode("\n", array_map(fn (int $n) => "/{$n} /new", range(1, 501)))));
    }

    public function test_no_list_can_send_visitors_around_in_a_circle()
    {
        // However the new address is written, as long as it is this site's.
        foreach (['/b', '/B/', '/b?x=1', '/b#part', '/b.md', '/index.php/b', 'https://bakery.test/b', 'https://OLD.bakery.test./b'] as $new) {
            $this->assertSame(
                ["Line 1: {$new} is an old address too, so visitors would be sent around in a circle."],
                $this->addresses->problems("/a {$new}\n/b /a-new"),
                $new,
            );
        }

        $this->assertCount(1, $this->addresses->problems('/a /a'));
    }

    public function test_the_list_reads_back_as_it_was_written_and_belongs_to_one_site()
    {
        $this->addresses->replace("/Our%20Story /about\n/2024 https://shop.example.com\n/caf%C3%A9 /menu");
        $list = "/our%20story /about\n/2024 https://shop.example.com\n/café /menu";

        $this->assertSame($list, $this->addresses->list());
        $this->addresses->replace($list);
        $this->assertSame($list, $this->addresses->list());

        $this->assertSame(url('/about'), $this->addresses->leadsTo('our%20story'));
        $this->assertSame(url('/menu'), $this->addresses->leadsTo('CAF%C3%A9'));
        $this->assertNull($this->addresses->leadsTo('cafe'));

        // A domain added after the list was saved can turn a line elsewhere
        // into a line here, which must not be followed around.
        $this->addresses->replace("/a https://new.test/b\n/b https://new.test/a");
        $this->assertSame('https://new.test/b', $this->addresses->leadsTo('a'));
        Site::query()->findOrFail(config()->integer('starsystem.default_site'))->update(['domains' => ['bakery.test', 'new.test']]);
        $this->asSite(Site::query()->findOrFail(config()->integer('starsystem.default_site')));
        $this->assertNull($this->addresses->leadsTo('a'));

        $this->asSite($this->makeSite('other.test', 'Other'));
        $this->assertSame('', $this->addresses->list());
        $this->assertNull($this->addresses->leadsTo('a'));
        $this->addresses->replace('/a /elsewhere');

        $this->asSite(Site::query()->findOrFail(config()->integer('starsystem.default_site')));
        $this->assertSame("/a https://new.test/b\n/b https://new.test/a", $this->addresses->list());
    }

    public function test_the_site_page_saves_the_list_and_names_a_wrong_line()
    {
        $admin = User::factory()->create();
        SiteUser::query()->where('user_id', $admin->id)->update(['role_id' => Role::builtIn(Role::ADMINISTRATOR)->id]);
        app(SiteAccess::class)->forget();
        $this->actingAs($admin);
        $save = fn (array $data) => $this->put(route('frontend.site.update'), ['theme' => '', 'routes' => [], ...$data]);

        $save(['old_addresses' => "/a /b\n/b /c"])->assertSessionHasErrors(['old_addresses' => 'Line 1: /b is an old address too, so visitors would be sent around in a circle.']);
        $this->assertSame('', $this->addresses->list());

        // Empty lines at the top count, or the wrong line would get corrected.
        $save(['old_addresses' => "\n\n/a /b\nwrong"])->assertSessionHasErrors(['old_addresses' => 'Line 4: write an old address and a new one, such as /old /new.']);

        $save(['old_addresses' => "/old-shop /shop\n"])->assertSessionHasNoErrors();
        $this->assertSame(['old_addresses' => true], Activity::query()->where('action', ActivityAction::SITE_UPDATED)->sole()->properties);
        $this->get('/admin/pages/frontend/site')->assertInertia(fn (Assert $page) => $page->where('props.oldAddresses', '/old-shop /shop'));

        // A save without the list keeps it, and changes nothing to log.
        $save([])->assertSessionHasNoErrors();
        $this->assertSame('/old-shop /shop', $this->addresses->list());
        $this->assertSame(1, Activity::query()->where('action', ActivityAction::SITE_UPDATED)->count());

        $save(['old_addresses' => ''])->assertSessionHasNoErrors();
        $this->assertSame('', $this->addresses->list());
    }
}
