<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Frontend\Contact\NewMessage;
use Modules\Frontend\Contact\VisitorMessage;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The contact form as a visitor meets it: where it is shown, what it takes and
 * what it refuses.
 */
class ContactFormTest extends TestCase
{
    use RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private const FIELDS = ['page' => 'contact', 'name' => 'Sari', 'email' => 'sari@mail.example', 'phone' => '', 'message' => "Do you bake for weddings?\r\nWe are 80."];

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        $this->loadWebsiteModule();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_a_visitor_writes_from_the_chosen_page_and_only_a_message_is_kept()
    {
        $entries = app(EntryManager::class);
        $pages = $this->pages();
        $entries->create($pages, ['slug' => 'home', 'title' => 'Home', 'published' => 1]);
        $entries->create($pages, ['slug' => 'about', 'title' => 'About', 'published' => 1]);
        $contact = $entries->create($pages, ['slug' => 'contact', 'title' => 'Contact', 'published' => 1]);
        $this->drain();
        $this->publish($pages);
        $this->choose('contact', 'We answer <soon>.');

        // Only the chosen page shows the form, and nothing on it is the visitor's own.
        $page = $this->visit('/contact')->assertOk();
        $page->assertSee('<form method="post" action="/_contact#contact-form">', false)
            ->assertSee('<input type="hidden" name="page" value="contact">', false)
            ->assertSee('We answer &lt;soon&gt;.', false);
        // The field that catches programs is moved away without giving a
        // right to left page something to scroll to.
        $page->assertSee('style="position:absolute;inset-inline-start:-9999px"', false)->assertDontSee('left:-9999px', false);
        $this->assertNoCookie($page);
        $this->visit('/about')->assertOk()->assertDontSee('contact-form');
        $this->visit('/')->assertOk()->assertDontSee('contact-form');

        // A good message is kept for this site and leads back to the page.
        $sent = $this->send()->assertStatus(303)->assertHeader('Location', '/contact?sent=1#contact-form');
        $this->assertStringContainsString('no-store', (string) $sent->headers->get('Cache-Control'));
        $this->assertNoCookie($sent);
        $this->visit('/contact?sent=1')->assertSee('Thank you. Your message has been sent.')->assertDontSee('<form', false);

        $row = VisitorMessage::query()->sole();
        $this->assertSame([$this->site->id, 'Sari', 'sari@mail.example', null, "Do you bake for weddings?\nWe are 80.", 'contact', false], [$row->tenant_id, $row->name, $row->email, $row->phone, $row->message, $row->page, $row->suspicious]);

        // A refused form is shown at the address it was sent to, which leads back to the page.
        $back = $this->visit('/_contact')->assertStatus(303)->assertHeader('Location', '/contact');
        $this->assertStringContainsString('no-store', (string) $back->headers->get('Cache-Control'));
        $this->assertNoCookie($back);

        // A refused one comes back with what was typed, escaped, and a sentence at each field.
        $refused = $this->send(['name' => '"><script>alert(1)</script>', 'email' => 'not an address', 'message' => '</textarea><script>alert(2)</script>', 'phone' => ['x']]);
        $refused->assertStatus(422)
            ->assertSee('Write an email address, such as name@example.com.')
            ->assertSee('&lt;/textarea&gt;&lt;script&gt;alert(2)&lt;/script&gt;', false)
            ->assertDontSee('<script>', false);
        $this->assertStringContainsString('no-store', (string) $refused->headers->get('Cache-Control'));
        $this->assertNoCookie($refused);
        $this->send(['name' => '   ', 'message' => str_repeat('a', 5001)])->assertStatus(422)
            ->assertSee('Write your name.')
            ->assertSee('Keep the message within 5,000 characters.');

        // A program that fills in the hidden field is told it worked, and nothing is kept.
        $this->send(['website' => 'https://spam.example'])->assertStatus(303);
        $this->assertSame(1, VisitorMessage::query()->count());

        // Another website can't send here.
        $this->send(headers: ['Origin' => 'https://elsewhere.example'])->assertForbidden();
        $this->send(headers: ['Origin' => 'null'])->assertForbidden();

        // Line breaks can't reach the headers of an email, and many links mark spam.
        $this->comingFrom('10.0.0.2')->send([
            'name' => "Eve\r\nBcc: all@mail.example",
            'message' => 'http://a.test https://b.test www.c.test http://d.test',
        ], ['Origin' => $this->address('/')])->assertStatus(303);
        $spam = VisitorMessage::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['Eve Bcc: all@mail.example', true], [$spam->name, $spam->suspicious]);

        // Ten in ten minutes from one address, wrong tries counted.
        foreach (range(1, 10) as $try) {
            $this->comingFrom('10.0.0.3')->send(['name' => ''])->assertStatus(422);
        }
        $this->send()->assertStatus(429)
            ->assertSee('Too many messages were sent just now. Try again later.')
            ->assertSee('Do you bake for weddings?');
        $this->comingFrom('10.0.0.4')->send()->assertStatus(303);

        // A block of IPv6 addresses counts as one.
        foreach (range(1, 10) as $last) {
            $this->comingFrom("2001:db8:1:2::{$last}")->send()->assertStatus(303);
        }
        $this->comingFrom('2001:db8:1:2:ffff::1')->send()->assertStatus(429);
        $this->comingFrom('2001:db8:1:3::1')->send()->assertStatus(303);

        // Thirty a day from one address, so one sender can't use up the site's day.
        // Wrong tries don't count towards these.
        $dayOf = fn (string $address): string => 'contact:'.$this->site->id.':'.hash('sha256', $address).':day';
        $this->assertSame(0, RateLimiter::attempts($dayOf('10.0.0.3')));
        RateLimiter::increment($dayOf('10.0.0.7'), 86400, 30);
        $this->comingFrom('10.0.0.7')->send()->assertStatus(429);
        $this->comingFrom('10.0.0.8')->send()->assertStatus(303);

        $owner = User::factory()->installOwner()->create();
        $fullAt = function () use ($owner): ?string {
            $at = $this->actingAs($owner)->get($this->address('/admin/pages/frontend/messages'))->assertOk()->inertiaProps('props.full_at');
            $this->app['auth']->forgetGuards();

            return $at;
        };

        // Likely spam has a day of 200 of its own, so it can't use up the others'.
        $links = ['message' => str_repeat('http://spam.test ', 4)];
        RateLimiter::increment('contact-spam:'.$this->site->id, 86400, 200);
        $this->comingFrom('10.0.0.9')->send($links)->assertStatus(429);
        $this->send()->assertStatus(303);
        $this->assertNull($fullAt());
        RateLimiter::clear('contact-spam:'.$this->site->id);

        // Two hundred a day of the others for the whole site, and the owner is told.
        $kept = VisitorMessage::query()->count();
        RateLimiter::increment('contact:'.$this->site->id, 86400, 200);
        $this->comingFrom('10.0.0.5')->send()->assertStatus(429);
        $this->assertSame($kept, VisitorMessage::query()->count());
        $this->assertSame(now()->toDateString(), substr((string) $fullAt(), 0, 10));
        RateLimiter::clear('contact:'.$this->site->id);

        $this->assertTheOwnerIsEmailed();

        // The network address is kept nowhere with a message.
        $this->assertStringNotContainsString('10.0.0.', (string) json_encode(DB::table('ss_visitor_messages')->get()));

        // The home page can hold the form too, at the root.
        $this->choose('home');
        $this->visit('/')->assertSee('<input type="hidden" name="page" value="home">', false);
        $this->comingFrom('10.0.0.6')->send(['page' => 'home'])->assertHeader('Location', '/?sent=1#contact-form');
        $this->send()->assertNotFound();
        $this->visit('/_contact')->assertHeader('Location', '/');

        // A page that isn't published, and a site with no page chosen, take nothing.
        $this->choose('contact');
        $entries->update($pages, $contact, ['slug' => 'contact', 'title' => 'Contact', 'published' => 0]);
        $this->drain();
        $this->visit('/contact')->assertNotFound()->assertDontSee('<form', false);
        $this->send()->assertNotFound();
        $this->visit('/_contact')->assertNotFound();
        $this->choose('');
        $this->visit('/_contact')->assertNotFound();
        $this->visit('/about')->assertDontSee('<form', false);
        $this->send(['page' => ''])->assertNotFound();
    }

    public function test_the_form_stays_with_its_page_and_the_owner_is_told_when_no_visitor_can_find_it()
    {
        $entries = app(EntryManager::class);
        $pages = $this->pages();
        $about = $entries->create($pages, ['slug' => 'about', 'title' => 'About', 'published' => 1]);
        $contact = $entries->create($pages, ['slug' => 'contact', 'title' => 'Contact', 'published' => 1]);
        $this->drain();
        $this->publish($pages);
        $this->choose('contact', 'Soon.');
        $this->actingAs(User::factory()->installOwner()->create());

        $save = function (int $id, string $slug, int $published) use ($entries, $pages): void {
            $entries->update($pages, $id, ['slug' => $slug, 'title' => 'Page', 'published' => $published]);
            $this->drain();
        };
        $chosen = fn (): string => $this->site->refresh()->settings['frontend']['contact']['page'];
        // What the dashboard and the Website page say about a form nobody can find.
        $told = function (): ?string {
            $parts = $this->get($this->address('/dashboard'))->assertOk()->inertiaProps('hookSlots.dashboard');
            $page = array_column(array_column($parts, 'props'), 'page')[0] ?? null;
            $this->assertSame($page === null, $this->get($this->address('/admin/pages/frontend/site'))->inertiaProps('props.contact_shown'));

            return $page;
        };

        $this->assertNull($told());

        // A preview of a published page has the form as visitors do.
        $preview = fn (int $id): string => $this->address(route('frontend.preview', ['model' => $pages, 'entry' => $id], absolute: false));
        $this->get($preview($contact))->assertSee('<button type="submit">', false)->assertDontSee('works once the page is published');

        // Renaming another page changes nothing, and renaming this one takes the form along.
        $save($about, 'story', 1);
        $this->assertSame('contact', $chosen());
        $save($contact, 'reach-us', 1);
        $this->assertSame('reach-us', $chosen());
        $this->assertSame('Soon.', $this->site->settings['frontend']['contact']['note']);
        $this->visit('/reach-us')->assertSee('<input type="hidden" name="page" value="reach-us">', false);

        // A draft is followed too, and until it is published the owner is told.
        $save($contact, 'reach-us', 0);
        $this->assertSame('reach-us', $told());
        $save($contact, 'write', 0);
        $this->assertSame('write', $chosen());

        // The preview of the draft shows the form with its button off.
        $this->get($preview($contact))->assertOk()
            ->assertSee('<button type="submit" disabled >', false)
            ->assertSee('This form works once the page is published.');
        $save($contact, 'write', 1);
        $this->assertNull($told());

        // The same for one in the trash, which can come back under another address.
        $entries->trash($pages, $entries->get($pages, $contact));
        $this->assertSame('write', $told());
        $entries->restore($pages, $entries->get($pages, $contact), instead: ['slug' => 'write-to-us']);
        $this->drain();
        $this->assertSame('write-to-us', $chosen());

        // Unless another page has taken its address meanwhile, and the form with it.
        $entries->trash($pages, $entries->get($pages, $contact));
        $entries->create($pages, ['slug' => 'write-to-us', 'title' => 'New', 'published' => 1]);
        $this->drain();
        $entries->restore($pages, $entries->get($pages, $contact), instead: ['slug' => 'old-write']);
        $this->drain();
        $this->assertSame('write-to-us', $chosen());
        $this->assertNull($told());
    }

    private function pages(): SchemaModel
    {
        return app(SchemaManager::class)->createModel(new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
        ]))->model;
    }

    /**
     * With no address set, or no mail on the install, nothing above sent any.
     */
    private function assertTheOwnerIsEmailed(): void
    {
        $this->choose('contact', email: 'owner@example.com');
        $last = fn () => VisitorMessage::query()->orderByDesc('id')->firstOrFail();

        // An install that only writes mail to a log reaches nobody, so none is sent.
        Mail::fake();
        config(['mail.default' => 'log']);
        $this->comingFrom('10.0.1.1')->send()->assertStatus(303);
        Mail::assertNothingOutgoing();

        config(['mail.default' => 'smtp']);
        $this->send(['name' => 'Sari & "Sons"', 'phone' => '0812', 'message' => '<b>Cake</b> for Saturday?'])->assertStatus(303);
        Mail::assertSent(NewMessage::class, 1);
        Mail::assertSent(NewMessage::class, function (NewMessage $mail) {
            $mail->assertSeeInText("Name: Sari & \"Sons\"\nEmail: sari@mail.example\nPhone: 0812\n\n<b>Cake</b> for Saturday?\n\n--");

            return $mail->hasTo('owner@example.com')
                && $mail->hasReplyTo('sari@mail.example')
                && $mail->hasSubject('New message from Sari & "Sons"');
        });

        // Likely spam is kept and not sent.
        $this->send(['message' => str_repeat('http://spam.test ', 4)])->assertStatus(303);
        Mail::assertSent(NewMessage::class, 1);
        $this->assertFalse($last()->mail_failed);

        // A mail server that fails loses nothing, and the list says so.
        Mail::swap(new MailManager($this->app));
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('The mail server is down.');
            }

            public function __toString(): string
            {
                return 'broken';
            }
        });
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'broken']]);

        $this->send(['message' => 'Still there?'])->assertStatus(303);
        $this->assertSame(['Still there?', true], [$last()->message, $last()->mail_failed]);
        config(['mail.default' => 'array']);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, string>  $headers
     */
    private function send(array $changes = [], array $headers = []): TestResponse
    {
        return $this->post($this->address('/_contact'), [...self::FIELDS, ...$changes], $headers);
    }

    private function comingFrom(string $address): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address]);
    }

    private function publish(SchemaModel $pages): void
    {
        $field = fn (string $key) => SchemaField::query()->where('model_id', $pages->id)->where('key', $key)->sole()->id;
        $row = [
            'model_id' => $pages->id,
            'path' => '',
            'slug_field' => $field('slug'),
            'title_field' => $field('title'),
            'published_field' => $field('published'),
            'list' => false,
            'home_slug' => 'home',
            'label' => 'Pages',
        ];

        $this->site->update(['settings' => ['frontend' => ['routes' => [$row]], 'public_access' => ['models' => [$row]]]]);
    }

    private function choose(string $page, string $note = '', string $email = ''): void
    {
        $settings = $this->site->refresh()->settings ?? [];
        $settings['frontend']['contact'] = ['page' => $page, 'email' => $email, 'note' => $note];
        $this->site->update(['settings' => $settings]);
    }

    private function assertNoCookie(TestResponse $response): void
    {
        $this->assertSame([], $response->headers->getCookies());
    }

    private function visit(string $path): TestResponse
    {
        return $this->get($this->address($path));
    }

    private function address(string $path): string
    {
        return 'http://'.$this->site->domains[0].($path === '/' ? '' : $path);
    }
}
