<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\StarDust\DailyJobs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The messages visitors sent, as the admin lists them and as time removes them.
 * Nothing here needs StarDust.
 */
class MessagesPageTest extends TestCase
{
    use CrossSite, RefreshDatabase, WithWebsiteModule;

    private const PAGE = '/admin/pages/frontend/messages';

    public function test_only_accounts_with_the_ability_see_or_change_a_message()
    {
        $this->loadWebsiteModule();
        $this->asSite($this->defaultSite());
        $message = $this->message($this->defaultSite()->id);

        $this->get(self::PAGE)->assertRedirect(route('login'));
        $this->delete(route('frontend.messages.destroy', $message))->assertRedirect(route('login'));

        foreach ([Role::EDITOR, Role::VIEWER] as $role) {
            $this->actingAs($this->memberAs($role));

            $this->get(self::PAGE)->assertForbidden();
            $this->post(route('frontend.messages.read', $message))->assertForbidden();
            $this->post(route('frontend.messages.read-all'))->assertForbidden();
            $this->delete(route('frontend.messages.destroy', $message))->assertForbidden();
            $this->assertSame([], $this->get(route('dashboard'))->assertOk()->inertiaProps('hookSlots.dashboard'));
        }

        $this->assertDatabaseHas('ss_visitor_messages', ['id' => $message, 'read_at' => null]);
    }

    public function test_an_administrator_reads_and_deletes_the_messages_of_this_site_only()
    {
        $this->loadWebsiteModule();
        $this->asSite($this->defaultSite());
        $first = $this->message($this->defaultSite()->id, mail: 'a?bcc=x@mail.example');
        $second = $this->message($this->defaultSite()->id);
        $elsewhere = $this->message($this->makeSite('other.test')->id);
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR));

        $this->get(self::PAGE)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('component', 'MessagesPage')
            ->has('props.messages', 2)
            ->where('props.messages.0.id', $second)
            ->where('props.messages.1.id', $first)
            ->where('props.messages.1.mailto', 'mailto:a%3Fbcc%3Dx@mail.example')
            ->where('props.messages.1.unread', true)
            ->where('props.unread', 2)
            ->where('props.older_url', null)
            ->where('props.newest_url', null)
        );
        $this->assertSame(2, $this->get(route('dashboard'))->inertiaProps('hookSlots.dashboard.0.props.count'));

        $this->from(self::PAGE)->post(route('frontend.messages.read', $first))->assertRedirect(self::PAGE);
        $this->assertSame(1, $this->get(self::PAGE)->inertiaProps('props.unread'));
        // One that came after the list was opened stays new, since nobody has seen it.
        $seen = $this->get(self::PAGE)->inertiaProps('props.newest_id');
        $late = $this->message($this->defaultSite()->id);
        $this->from(self::PAGE)->post(route('frontend.messages.read-all'), ['up_to' => $seen])->assertRedirect(self::PAGE);
        $this->assertSame(1, $this->get(self::PAGE)->inertiaProps('props.unread'));
        $this->assertDatabaseHas('ss_visitor_messages', ['id' => $late, 'read_at' => null]);
        $this->from(self::PAGE)->post(route('frontend.messages.read-all'), ['up_to' => $late])->assertRedirect(self::PAGE);
        $this->assertSame(0, $this->get(self::PAGE)->inertiaProps('props.unread'));

        $this->post(route('frontend.messages.read', $elsewhere))->assertNotFound();
        $this->delete(route('frontend.messages.destroy', $elsewhere))->assertNotFound();
        $this->from(self::PAGE)->delete(route('frontend.messages.destroy', $first))->assertRedirect(self::PAGE);

        // Reading all of them left the other site's one unread.
        $this->assertDatabaseHas('ss_visitor_messages', ['id' => $elsewhere, 'read_at' => null]);
        $this->assertSame([$second, $elsewhere, $late], DB::table('ss_visitor_messages')->orderBy('id')->pluck('id')->all());
    }

    public function test_older_messages_are_on_further_pages()
    {
        $this->loadWebsiteModule();
        $this->asSite($this->defaultSite());
        $ids = array_map(fn () => $this->message($this->defaultSite()->id), range(1, 52));
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR));

        $older = $this->get(self::PAGE)->inertiaProps('props.older_url');

        $this->assertSame(self::PAGE.'?before='.$ids[2], $older);
        $this->get($older)->assertInertia(fn (Assert $page) => $page
            ->has('props.messages', 2)
            ->where('props.messages.0.id', $ids[1])
            ->where('props.older_url', null)
            ->where('props.newest_url', self::PAGE)
            ->where('props.newest_id', $ids[51])
        );
    }

    /**
     * No module is switched on here, so this also shows that switching the
     * website module off doesn't keep messages for longer.
     */
    public function test_messages_older_than_a_year_are_deleted_on_every_site()
    {
        $old = [$this->message($this->defaultSite()->id, 366), $this->message($this->makeSite('other.test')->id, 400)];
        $kept = $this->message($this->defaultSite()->id, 364);

        while (app(DailyJobs::class)->runNext() !== null) {
            // One job a call, so call until none is owed.
        }

        $this->assertSame([], DB::table('ss_visitor_messages')->whereIn('id', $old)->pluck('id')->all());
        $this->assertSame([$kept], DB::table('ss_visitor_messages')->pluck('id')->all());
    }

    private function message(int $site, int $daysAgo = 0, string $mail = 'sari@mail.example'): int
    {
        return (int) DB::table('ss_visitor_messages')->insertGetId([
            'tenant_id' => $site,
            'name' => 'Sari',
            'email' => $mail,
            'message' => 'Do you bake for weddings?',
            'page' => 'contact',
            'created_at' => now()->subDays($daysAgo),
        ]);
    }

    private function memberAs(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }
}
