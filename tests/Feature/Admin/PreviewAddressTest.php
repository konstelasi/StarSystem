<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Activity\ActivityAction;
use App\Activity\ActivityDescriber;
use App\Models\Activity;
use App\Preview\PreviewAddress;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

class PreviewAddressTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    private const FULL = 'Write a full address, such as https://www.example.com/preview.';

    private const HTTPS = 'The address has to start with https. Only a website on your own computer can use http.';

    private const EVERY_MODEL = 'You need to be able to view the entries of every model to set this, because they are previewed there.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->asSite($this->defaultSite());
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_only_an_address_that_can_hold_a_code_is_saved()
    {
        $this->actingAs($this->person([Ability::KEYS_VIEW, Ability::KEYS_CREATE, Ability::ENTRIES_VIEW]));

        $refused = [
            '' => self::FULL,
            'www.example.com/preview' => self::FULL,
            '/preview' => self::FULL,
            'ftp://example.com/preview' => self::FULL,
            'javascript://example.com/%0Aalert(1)' => self::FULL,
            'https://example.com/a b' => self::FULL,
            "https://example.com/a\r\nX-Other: 1" => self::FULL,
            'https://example.com\\@evil.example/' => self::FULL,
            'https://example.com/'.str_repeat('a', 481) => self::FULL,
            'http://example.com/preview' => self::HTTPS,
            'http://localhost.example.com/preview' => self::HTTPS,
            'https://ada@example.com/preview' => 'Leave the user name and password out of the address.',
            'https://ada:secret@example.com/preview' => 'Leave the user name and password out of the address.',
            'https://example.com/preview#' => 'Leave out the # and what follows it.',
            'https://example.com/preview#top' => 'Leave out the # and what follows it.',
            'https://example.com/preview?preview_code=1' => 'Leave out preview_code. StarSystem adds it.',
            'https://example.com/preview?a=1&preview%5Fcode' => 'Leave out preview_code. StarSystem adds it.',
        ];

        foreach ($refused as $address => $message) {
            $this->assertSame($message, $this->address()->problem($address), $address);
        }

        foreach (['https://example.com/'.str_repeat('a', 480), 'http://localhost:3000/preview', 'http://127.0.0.1/preview', 'http://[::1]:3000/preview', 'http://shop.localhost/preview', 'https://intranet/preview?lang=id'] as $address) {
            $this->assertNull($this->address()->problem($address), $address);
        }

        $this->from(route('admin.preview-address.edit'))
            ->put(route('admin.preview-address.update'), ['address' => 'http://example.com'])
            ->assertSessionHasErrors(['address' => self::HTTPS]);
        $this->put(route('admin.preview-address.update'), ['address' => ['https://example.com']])
            ->assertSessionHasErrors(['address' => self::FULL]);
        $this->assertNull($this->address()->get());

        $this->put(route('admin.preview-address.update'), ['address' => 'http://localhost:3000/preview'])->assertSessionHasNoErrors();
        $this->assertSame('http://localhost:3000/preview', $this->address()->get());
        $this->assertSame('localhost:3000', $this->address()->host());
    }

    public function test_it_is_seen_set_and_removed_by_who_may()
    {
        $posts = $this->model('posts');
        $this->model('orders');

        $this->get(route('admin.preview-address.edit'))->assertRedirect(route('login'));

        // Creating keys is not enough for someone who views one model only.
        $this->actingAs($this->person([Ability::KEYS_VIEW, Ability::KEYS_CREATE], [$posts->id => [Ability::ENTRIES_VIEW]]));
        $this->get(route('admin.preview-address.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/PreviewAddress')
            ->where('address', null)
            ->where('viewsEveryModel', false)
            ->where('hasPublicModel', false));
        $this->put(route('admin.preview-address.update'), ['address' => 'https://www.example.com/preview'])
            ->assertSessionHasErrors(['address' => self::EVERY_MODEL]);
        $this->delete(route('admin.preview-address.destroy'))->assertForbidden();
        $this->assertNull($this->address()->get());

        // Viewing everything is not enough without the right to create keys.
        $this->actingAs($this->person([Ability::KEYS_VIEW, Ability::ENTRIES_VIEW]));
        $this->put(route('admin.preview-address.update'), ['address' => 'https://www.example.com/preview'])->assertForbidden();

        $this->actingAs($this->person([Ability::ENTRIES_VIEW]));
        $this->get(route('admin.preview-address.edit'))->assertForbidden();

        $setter = $this->person([Ability::KEYS_VIEW, Ability::KEYS_CREATE, Ability::ENTRIES_VIEW]);
        $this->actingAs($setter);
        $address = 'https://www.example.com/private-word?secret=abc';
        $this->put(route('admin.preview-address.update'), ['address' => $address])
            ->assertRedirect(route('admin.preview-address.edit'))
            ->assertInertiaFlash('toast.message', 'Preview address saved.');
        app(PublicAccess::class)->put(new PublicModel($posts->id, null));
        $this->get(route('admin.preview-address.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('address', $address)
            ->where('viewsEveryModel', true)
            ->where('hasPublicModel', true));

        // Saving it again changes nothing, so previews that are open stay.
        $mark = $this->address()->mark();
        $this->put(route('admin.preview-address.update'), ['address' => $address])->assertSessionHasNoErrors();
        $this->assertSame($mark, $this->address()->mark());

        // Revoking keys is enough to remove it, whatever else is held.
        $this->actingAs($this->person([Ability::KEYS_REVOKE]));
        $this->delete(route('admin.preview-address.destroy'))->assertInertiaFlash('toast.message', 'Preview address removed.');
        $this->assertNull($this->address()->get());
        $this->delete(route('admin.preview-address.destroy'))->assertRedirect();

        $this->actingAs($setter);
        $this->put(route('admin.preview-address.update'), ['address' => $address])->assertSessionHasNoErrors();
        $this->assertNotSame($mark, $this->address()->mark());

        $logged = Activity::query()->whereIn('action', [ActivityAction::PREVIEW_ADDRESS_SET, ActivityAction::PREVIEW_ADDRESS_REMOVED])->orderBy('id')->get();
        $this->assertSame(
            [ActivityAction::PREVIEW_ADDRESS_SET, ActivityAction::PREVIEW_ADDRESS_REMOVED, ActivityAction::PREVIEW_ADDRESS_SET],
            $logged->pluck('action')->all(),
        );

        foreach ($logged as $row) {
            $this->assertSame(['host' => 'www.example.com'], $row->properties);
            $this->assertSame(['opens on www.example.com'], ActivityDescriber::details($row));
            $this->assertStringNotContainsString('private-word', (string) json_encode($row->toArray()));
        }

        // A password that was not confirmed lately is asked for.
        $this->withSession(['auth.password_confirmed_at' => 0])
            ->delete(route('admin.preview-address.destroy'))
            ->assertRedirect(route('password.confirm'));
        $this->assertSame($address, $this->address()->get());
    }

    public function test_each_site_has_its_own_address()
    {
        config(['starsystem.multisite' => true]);
        $one = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');

        $this->assertInvisibleAcrossSites(
            $one,
            $other,
            fn () => $this->address()->set('https://www.example.com/preview'),
            fn () => $this->address()->get() === null ? [] : [$this->address()->get()],
        );
    }

    private function address(): PreviewAddress
    {
        return app(PreviewAddress::class);
    }
}
