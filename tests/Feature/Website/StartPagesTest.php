<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Modules\Frontend\Start\OwnFacts;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakesAiProvider;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The pages AI help proposes and writes once the starter site is made, saved
 * one at a time by the person.
 */
class StartPagesTest extends TestCase
{
    use CrossSite, FakesAiProvider, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private const ABOUT = 'We are a bakery in Bandung, open from 8 to 5. We bake sourdough for families.';

    private User $owner;

    private int $roles = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->loadWebsiteModule();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_a_description_becomes_a_list_of_pages_and_nothing_is_saved()
    {
        $this->starter();
        $pages = $this->model();
        $this->connectAi();
        $this->answer(['pages' => [
            $this->planned('home', 'Home'),
            $this->planned('about', 'About us', "Who bakes,\n  and since 1998."),
            $this->planned('contact', 'Contact'),
            $this->planned('new', ''),
            $this->planned('new', 'about US'),
            'a page',
            $this->planned('about', 'Our story'),
            $this->planned('new', 'Bread'),
            $this->planned('new', 'Cakes'),
            $this->planned('new', str_repeat('a', 70)),
            $this->planned('new', 'Seventh'),
        ]], ['pages' => []]);

        $listed = $this->plan()->assertOk()->json('pages');

        $this->assertSame(['About us', 'Contact', 'Our story', 'Bread', 'Cakes', 'Home'], array_column($listed, 'title'));
        $this->assertSame(['about', 'contact', 'new', 'new', 'new', 'home'], array_column($listed, 'kind'));
        $this->assertSame([true, true, false, false, false, true], array_column($listed, 'fills'));
        $this->assertSame('Who bakes, and since [Add a number].', $listed[0]['purpose']);
        $this->assertCount(3, app(EntryManager::class)->page($pages, null)->rows);
        $this->assertStringContainsString('claims nothing about the business', (string) json_encode(Http::recorded()[0][0]->data()));

        $this->plan()->assertUnprocessable()
            ->assertExactJson(['message' => 'The answer held no page to propose. Try again with a few more words.']);
    }

    public function test_it_needs_ai_help_and_the_right_to_set_up_the_site()
    {
        $this->starter();

        // With no provider, only someone who could connect one hears of it.
        $this->assertSame(['connect_url' => '/admin/ai'], $this->offer());
        $this->actingAs($this->account(['frontend.update', 'models.create', 'public_access.update', 'entries.create', 'entries.publish', 'ai.use']));
        $this->assertNull($this->offer());

        $this->connectAi();
        Http::fake();
        $this->assertSame('/admin/pages/frontend/start/plan', $this->offer()['plan_url']);
        $this->actingAs($this->owner);

        $this->plan('')->assertJsonValidationErrors('about');
        $this->plan(str_repeat('a', 1501))->assertJsonValidationErrors('about');

        // Everything the starter takes, but no AI help, and then the other way round.
        $this->actingAs($this->account(['frontend.update', 'models.create', 'public_access.update', 'entries.create', 'entries.publish']));
        $this->assertNull($this->offer());
        $this->plan()->assertForbidden();
        $this->actingAs($this->account(['frontend.update', 'entries.create', 'ai.use']));
        $this->plan()->assertForbidden();

        Http::assertNothingSent();

        // The part goes with the box.
        $this->actingAs($this->owner)->delete($this->address('/admin/pages/frontend/start'))->assertRedirect();
        $this->plan()->assertNotFound();
    }

    public function test_a_page_is_written_without_what_nobody_said_and_saved_nowhere()
    {
        $this->starter();
        $pages = $this->model();
        $this->connectAi();
        $this->answer(['blocks' => [
            // Words for a button with no address would be read here and shown nowhere.
            $this->block('hero', ['title' => 'Bread from Bandung', 'text' => 'Open 08.00 to 5. Call 0812 3456 789.', 'button_text' => 'Order now']),
            $this->block('text', ['body' => '<p>Sourdough since 1998.</p><ul><li>Mail hello+orders@bakery.example.com</li><li>See www.bakery.example.com.</li></ul>']),
            $this->block('quote', ['text' => 'Best bread in town.', 'name' => 'A happy customer']),
            $this->block('question', ['question' => 'Do you deliver?']),
            $this->block('picture', ['caption' => 'Our oven']),
        ]]);

        $written = $this->write('About us')->assertOk()->json();

        $this->assertSame([
            ['type' => 'hero', 'data' => ['title' => 'Bread from Bandung', 'text' => 'Open 08.00 to 5. Call [Add a number].']],
            ['type' => 'text', 'data' => ['body' => '<p>Sourdough since [Add a number].</p><ul><li>Mail [Add your email address]</li><li>See [Add a web address].</li></ul>']],
        ], $written['blocks']);
        $this->assertSame(['Bread from Bandung', 'Open 08.00 to 5. Call [Add a number].'], $written['read'][0]['lines']);
        $this->assertSame(['Sourdough since [Add a number].', 'Mail [Add your email address]', 'See [Add a web address].'], $written['read'][1]['lines']);
        $this->assertTrue($written['gaps']);
        $this->assertCount(3, app(EntryManager::class)->page($pages, null)->rows);

        $sent = json_decode($this->sentToAi()['messages'][0]['content'][0]['text'], true);
        $this->assertStringContainsString(self::ABOUT, $sent['request']);
        $this->assertStringContainsString('Write the page "About us"', $sent['request']);
        $this->assertStringContainsString('[Add your phone number]', $sent['request']);
        $this->assertLessThanOrEqual(2000, mb_strlen($sent['request']));
        $types = array_column($sent['blocks'], 'type');
        $this->assertNotContains('quote', $types);
        $this->assertNotContains('picture', $types);
    }

    public function test_the_purpose_of_a_page_is_passed_on_as_a_guess_and_is_what_gets_cut()
    {
        $this->starter();
        $this->connectAi();
        $this->answer(['blocks' => [$this->block('text', ['body' => '<p>We bake.</p>'])]]);
        $about = str_repeat('bread ', 249).'bakery';
        $purpose = str_repeat('deliver ', 24).'for free';

        $this->write(str_repeat('a', 60), about: $about, purpose: $purpose)->assertOk();

        $request = json_decode($this->sentToAi()['messages'][0]['content'][0]['text'], true)['request'];
        $this->assertStringContainsString($about, $request);
        $this->assertLessThanOrEqual(2000, mb_strlen($request));
        $this->assertStringContainsString('a guess that is no source of facts: deliver', $request);
        $this->assertLessThan(strpos($request, 'The words of the person'), strpos($request, 'deliver'));
    }

    public function test_the_home_page_is_written_with_no_gap_since_it_is_online_at_once()
    {
        $this->starter();
        $this->connectAi();
        $dated = $this->block('hero', ['title' => 'Bread since 1998']);
        $this->answer(['blocks' => [
            $dated,
            $this->block('hero', ['title' => 'A bakery in [Your town]']),
            $this->block('text', ['body' => '<p>Sourdough for families.</p>']),
            $this->block('text', ['body' => '<p>Order at bandungbread.com today.</p>']),
        ]], ['blocks' => [$dated]]);

        $written = $this->write('Home', home: true)->assertOk()->json();

        $this->assertSame([['type' => 'text', 'data' => ['body' => '<p>Sourdough for families.</p>']]], $written['blocks']);
        $this->assertFalse($written['gaps']);
        $this->write('Home', home: true)->assertUnprocessable()
            ->assertExactJson(['message' => 'Every part of the answer needed a figure or an address you did not give. Add it to the description, or write the home page yourself.']);
    }

    public function test_a_number_the_person_gave_stays_however_it_is_grouped()
    {
        $facts = app(OwnFacts::class);

        $this->assertSame('Call 081234567890.', $facts->keep('Call 081234567890.', 'call 0812-3456-7890'));
        $this->assertSame('Call 0812-3456-7890.', $facts->keep('Call 0812-3456-7890.', 'call 081234567890'));
        $this->assertSame('Call [Add a number].', $facts->keep('Call 0812-3456-7891.', 'call 081234567890'));
    }

    public function test_a_web_address_stays_only_when_the_person_gave_it()
    {
        $facts = app(OwnFacts::class);
        $said = 'We bake in Bandung, see rotikita.com or mail hi@rotikita.com';
        $gap = '[Add a web address]';

        foreach ([
            'Order at bandungbread.com today.' => "Order at {$gap} today.",
            'Order at https://rotikita.com today.' => null,
            'www.rotikita.com' => null,
            'rotikita.com/menu.' => "{$gap}.",
            // The start of an address the person gave is another address.
            'See rotikita.co today.' => "See {$gap} today.",
            'Mail hi@rotikita.com.' => null,
            'Fresh, e.g. bread. Come in.' => null,
        ] as $text => $kept) {
            $this->assertSame($kept ?? $text, $facts->keep($text, $said), $text);
        }
    }

    public function test_no_gap_is_left_cut_in_half()
    {
        $this->starter();
        $this->connectAi();
        // Its title takes 255 characters, and the gap is longer than the figure.
        $long = $this->block('hero', ['title' => str_repeat('a', 244).' for 1998']);
        $text = $this->block('text', ['body' => '<p>We bake.</p>']);
        $this->answer(['blocks' => [$long]], ['blocks' => [$long, $text]]);

        $written = $this->write('About us')->assertOk()->json();

        $this->assertSame(str_repeat('a', 244).' for', $written['blocks'][0]['data']['title']);
        $this->assertFalse($written['gaps']);

        // On the home page the value still goes, since its sentence lost a word.
        $this->assertSame(['text'], array_column($this->write('Home', home: true)->assertOk()->json('blocks'), 'type'));
    }

    public function test_no_proposed_title_holds_a_gap()
    {
        $this->starter();
        $this->connectAi();
        $pages = ['pages' => [
            $this->planned('home', 'Home since 1998'),
            $this->planned('about', 'Our 25 bakers'),
            $this->planned('contact', 'Contact'),
            $this->planned('new', '7 reasons to choose us'),
            $this->planned('new', str_repeat('a', 56).' 199'),
            $this->planned('new', 'Bread', str_repeat('a', 190).' since 1998'),
        ]];
        $this->answer($pages, $pages);

        $listed = $this->plan()->assertOk()->json('pages');

        $this->assertSame(['About', 'Contact', 'Bread', 'Home'], array_column($listed, 'title'));
        $this->assertSame(str_repeat('a', 190).' since', $listed[2]['purpose']);

        $this->site->update(['locale' => 'id']);
        $this->assertSame(['Tentang kami', 'Contact', 'Bread', 'Beranda'], array_column($this->plan()->assertOk()->json('pages'), 'title'));
    }

    public function test_a_saved_page_is_a_draft_and_only_untouched_ones_are_filled()
    {
        $this->starter();
        $pages = $this->model();
        $entries = app(EntryManager::class);
        $made = $this->site->refresh()->settings['frontend']['start']['entries'];
        $text = fn (string $html) => [['type' => 'text', 'data' => ['body' => $html]]];

        // The untouched About draft is filled in place, and its address stays.
        $about = $this->save('about', 'Who we are', $text('<p onclick="x()">We bake.<script>alert(1)</script><img src="https://example.net/a.png"></p>'))
            ->assertOk()->assertJsonPath('published', false)->json('url');
        $this->assertStringEndsWith("/entries/{$made['about']}", $about);
        $filled = $entries->get($pages, $made['about']);
        $this->assertSame(['Who we are', 'about', 0], [$filled->fields['title'], $filled->fields['address'], (int) $filled->fields['published']]);
        $this->assertSame('<p>We bake.</p>', $filled->fields['body'][0]['data']['body']);
        $this->visit('/about')->assertNotFound();

        // Saved again it is no longer untouched, so it becomes a second page.
        $second = $this->save('about', 'About', $text('<p>Still us.</p>'))->assertOk()->json('url');
        $this->assertNotSame($about, $second);
        $this->save('new', 'About', $text('<p>Third.</p>'))->assertOk();
        $this->save('new', 'Admin', $text('<p>Not ours.</p>'))->assertOk();
        $this->save('new', '!!', $text('<p>No letters.</p>'))->assertOk();
        $addresses = array_map(fn ($entry) => $entry->fields['address'], $entries->page($pages, null)->rows);
        sort($addresses);
        $this->assertSame(['about', 'about-2', 'about-3', 'admin-2', 'contact', 'home', 'page'], $addresses);

        // The home page is online, so it takes no gap, in its words or in its title.
        $hero = fn (string $title) => [['type' => 'hero', 'data' => ['title' => $title]]];
        $gap = 'The home page is online, and this text still has a gap in square brackets. Leave it out, or write the page by hand.';
        $this->save('home', 'Home', $hero('Fresh bread [Add a number]'))->assertUnprocessable()->assertJsonPath('message', $gap);
        $this->save('home', 'Home [Add a number]', $hero('Fresh bread'))->assertUnprocessable()->assertJsonPath('message', $gap);
        $this->assertSame(1, $entries->version($entries->get($pages, $made['home'])));

        // It is filled only as the starter left it.
        $this->save('home', 'Home', [['type' => 'hero', 'data' => ['title' => 'Fresh bread', 'picture' => 'a-made-up-id', 'button_link' => 'https://other.example.net']]])
            ->assertOk()->assertJsonPath('published', true);
        $this->visit('/')->assertOk()->assertSee('Fresh bread')->assertDontSee('other.example.net');
        $home = $entries->get($pages, $made['home']);
        $this->assertArrayNotHasKey('button_link', array_filter($home->fields['body'][0]['data']));
        $this->save('home', 'Home', $text('<p>Again.</p>'))->assertUnprocessable()
            ->assertJsonPath('message', 'The home page has changed since the starter site made it, so it stays as it is. Open it to change it.');

        // What is no block of this site is refused, and so is an empty page.
        $this->save('new', 'Odd', [['type' => 'shop.product', 'data' => ['name' => 'Bread']]])->assertUnprocessable();
        $this->save('new', 'Odd', [['type' => 'question', 'data' => ['question' => 'Why?']]])->assertUnprocessable();
        $this->save('new', '', $text('<p>x</p>'))->assertJsonValidationErrors('title');
        $this->save('new', 'Odd', [])->assertJsonValidationErrors('blocks');
        $this->assertCount(7, $entries->page($pages, null)->rows);

        // With the About and Home pages gone from untouched, a new list says so.
        $this->connectAi();
        $proposed = ['pages' => [
            $this->planned('home', 'Home'), $this->planned('about', 'About'), $this->planned('contact', 'Contact'),
            $this->planned('new', 'Third'), $this->planned('new', 'About 2'), $this->planned('new', 'Admin'),
        ]];
        $this->answer($proposed, $proposed);
        $about = self::ABOUT.' We have 2 ovens.';
        $listed = $this->plan($about)->assertOk()->json('pages');
        $this->assertSame(['new', 'contact', 'new', 'new', 'new'], array_column($listed, 'kind'));
        $this->assertSame([false, true, false, false, false], array_column($listed, 'fills'));
        // The starter's About is there, and so is a page at "about-2". None is at "admin".
        $this->assertSame([true, false, false, true, false], array_column($listed, 'exists'));

        // Someone who may not see the pages isn't told which there are.
        $this->actingAs($this->account(['frontend.update', 'models.create', 'public_access.update', 'entries.create', 'entries.publish', 'ai.use']));
        $this->assertSame([false, false, false, false, false], array_column($this->plan($about)->assertOk()->json('pages'), 'exists'));
    }

    /**
     * A site with the starter's pages, and its owner signed in.
     */
    private function starter(): void
    {
        config(['starsystem.multisite' => true]);
        $this->actingAs($this->owner = User::factory()->installOwner()->create());

        for ($round = 0; $round < 8 && ($this->site->refresh()->settings['frontend']['start']['state'] ?? 'working') === 'working'; $round++) {
            $this->post($this->address('/admin/pages/frontend/start'))->assertSessionHasNoErrors();
            $this->drain();
        }

        $this->assertSame('done', $this->site->refresh()->settings['frontend']['start']['state']);
    }

    /**
     * What the dashboard offers to write.
     *
     * @return array<string, string>|null
     */
    private function offer(): ?array
    {
        return $this->get($this->address('/dashboard'))->assertOk()->inertiaProps('hookSlots.dashboard')[0]['props']['write'] ?? null;
    }

    private function model(): SchemaModel
    {
        return SchemaModel::query()->where('slug', 'pages')->firstOrFail();
    }

    /**
     * @param  list<string>  $abilities
     */
    private function account(array $abilities): User
    {
        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Role '.++$this->roles]);
        $role->syncAbilities($abilities);
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    /**
     * What the provider answers, in the order it is asked.
     *
     * @param  array<string, mixed>  ...$answers
     */
    private function answer(array ...$answers): void
    {
        $sequence = Http::sequence();

        foreach ($answers as $answer) {
            $sequence->pushResponse($this->anthropicAnswer($answer));
        }

        Http::fake(['*' => $sequence]);
    }

    /**
     * @return array{kind: string, title: string, purpose: string}
     */
    private function planned(string $kind, string $title, string $purpose = 'Says something.'): array
    {
        return ['kind' => $kind, 'title' => $title, 'purpose' => $purpose];
    }

    private function plan(string $about = self::ABOUT): TestResponse
    {
        return $this->postJson($this->address('/admin/pages/frontend/start/plan'), ['about' => $about]);
    }

    /**
     * @param  array<string, string>  $texts
     * @return array<string, mixed>
     */
    private function block(string $type, array $texts): array
    {
        return ['type' => $type, 'texts' => array_map(fn (string $value, string $text) => ['value' => $value, 'text' => $text], array_keys($texts), $texts)];
    }

    private function write(string $title, bool $home = false, string $about = self::ABOUT, string $purpose = 'Who bakes.'): TestResponse
    {
        return $this->postJson($this->address('/admin/pages/frontend/start/page'), compact('about', 'title', 'purpose', 'home'));
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     */
    private function save(string $kind, string $title, array $blocks): TestResponse
    {
        return $this->postJson($this->address('/admin/pages/frontend/start/save'), ['kind' => $kind, 'title' => $title, 'blocks' => $blocks]);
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
