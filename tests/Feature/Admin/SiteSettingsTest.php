<?php

namespace Tests\Feature\Admin;

use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class SiteSettingsTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        $this->defaultSite()->update(['name' => 'Toko', 'domains' => ['toko.example', 'www.toko.example']]);

        $this->admin = $this->memberAs(Role::ADMINISTRATOR);
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function memberAs(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);

        return $user;
    }

    /**
     * @param  list<string>  $domains
     */
    private function save(array $domains, string $main, string $name = 'Toko', string $host = 'toko.example', string $timezone = 'UTC')
    {
        return $this->put("http://{$host}/admin/site-settings", ['name' => $name, 'timezone' => $timezone, 'domains' => $domains, 'main' => $main]);
    }

    public function test_only_roles_with_the_site_abilities_get_in()
    {
        foreach ([Role::EDITOR, Role::VIEWER] as $role) {
            $this->actingAs($this->memberAs($role))->get(route('admin.site-settings.edit'))->assertForbidden();
            $this->actingAs($this->memberAs($role))->put(route('admin.site-settings.update'))->assertForbidden();
        }
    }

    public function test_the_page_shows_the_name_the_domains_and_the_main_one()
    {
        $this->get('http://toko.example/admin/site-settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/SiteSettings')
                ->where('siteName', 'Toko')
                ->where('domains', ['toko.example', 'www.toko.example'])
                ->where('mainDomain', 'toko.example')
                ->where('currentHost', 'toko.example')
                ->where('editable', true)
            );
    }

    public function test_saving_lower_cases_domains_puts_the_main_one_first_and_is_logged()
    {
        $this->save(['toko.example', ' WWW.Toko.example. ', 'toko.co.id'], 'Toko.co.id', 'Toko Baru')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $site = $this->defaultSite();
        $this->assertSame('Toko Baru', $site->name);
        $this->assertSame(['toko.co.id', 'toko.example', 'www.toko.example'], $site->domains);
        $this->assertSame('toko.co.id', $site->mainDomain());

        $row = Activity::query()->where('action', ActivityAction::SITE_UPDATED)->sole();
        $this->assertSame('toko.co.id', $row->properties['main_domain']);
        $this->assertSame('Toko Baru', $row->properties['name']);
    }

    public function test_the_language_is_saved_and_logged_and_only_a_listed_one_is_taken()
    {
        $send = fn (string $locale) => $this->put('http://toko.example/admin/site-settings', ['name' => 'Toko', 'timezone' => 'UTC', 'locale' => $locale, 'domains' => ['toko.example'], 'main' => 'toko.example']);

        $send('id')->assertSessionHasNoErrors();
        $this->assertSame('id', $this->defaultSite()->locale);
        $this->assertSame('Bahasa Indonesia', Activity::query()->where('action', ActivityAction::SITE_UPDATED)->sole()->properties['language']);

        $send('xx')->assertSessionHasErrors('locale');

        // A code set some other way survives a save of the page.
        $this->defaultSite()->update(['locale' => 'su']);
        $send('su')->assertSessionHasNoErrors();
        $this->assertSame('su', $this->defaultSite()->locale);
    }

    public function test_anything_but_a_host_name_is_refused()
    {
        foreach (['https://toko.example', 'toko.example:8080', 'toko.example/admin', 'toko example', '-toko.example', 'toko..example'] as $typed) {
            $this->save([$typed], $typed)->assertSessionHasErrors('domains.0');
        }

        $this->save([], 'toko.example')->assertSessionHasErrors('domains');
        $this->save(['toko.example', 'TOKO.example'], 'toko.example')->assertSessionHasErrors('domains.1');
        $this->assertSame(['toko.example', 'www.toko.example'], $this->defaultSite()->domains);
    }

    public function test_the_time_zone_is_saved_and_must_be_a_real_one()
    {
        $domains = ['toko.example', 'www.toko.example'];

        $this->save($domains, 'toko.example', timezone: 'Mars/Olympus')->assertSessionHasErrors('timezone');
        $this->assertSame('UTC', $this->defaultSite()->timezone);

        $this->save($domains, 'toko.example', timezone: 'Asia/Jakarta')->assertSessionHasNoErrors();
        $this->assertSame('Asia/Jakarta', $this->defaultSite()->timezone);
        $this->assertSame('Asia/Jakarta', Activity::query()->sole()->properties['timezone']);
    }

    public function test_the_main_domain_and_the_one_in_use_cannot_be_removed()
    {
        $this->save(['www.toko.example'], 'toko.example')->assertSessionHasErrors('main');
        $this->save(['www.toko.example'], 'www.toko.example')->assertSessionHasErrors('domains');

        // From the other address, the same change is fine.
        $this->save(['www.toko.example'], 'www.toko.example', host: 'www.toko.example')->assertSessionHasNoErrors();
        $this->assertSame(['www.toko.example'], $this->defaultSite()->domains);
    }

    public function test_a_domain_another_site_lists_is_refused()
    {
        $this->makeSite('blog.example');

        $this->save(['toko.example', 'blog.example'], 'toko.example')->assertSessionHasErrors('domains.1');
    }

    public function test_changing_the_domains_asks_for_the_password_again()
    {
        $this->withSession(['auth.password_confirmed_at' => 0])
            ->put(route('admin.site-settings.update'))
            ->assertRedirect(route('password.confirm'));
    }
}
