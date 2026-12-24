<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Activity\ActivityAction;
use App\Activity\ActivityDescriber;
use App\Api\ApiKeyRejected;
use App\Api\ApiKeys;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ApiKeySecret;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * Making, rotating and revoking keys, what a token opens, and what a person
 * may put in one.
 */
class ApiKeysTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
    }

    private function assertRejected(string $reason, string $token, string $ip = '10.0.0.1'): ApiKeyRejected
    {
        try {
            $this->keys()->authenticate($token, $ip);
        } catch (ApiKeyRejected $e) {
            $this->assertSame($reason, $e->reason);

            return $e;
        }

        $this->fail("The key was accepted. Expected {$reason}.");
    }

    private function wrongSecret(string $token): string
    {
        return substr($token, 0, 16).str_repeat('0', 43);
    }

    public function test_a_token_opens_its_key_and_only_its_hash_is_stored()
    {
        ['key' => $key, 'token' => $token] = $this->keys()->create(User::factory()->create(), 'Booking form', [Ability::MEDIA_VIEW], []);

        $this->assertMatchesRegularExpression('/^ssk_[A-Za-z0-9]{55}$/', $token);
        $this->assertTrue($this->keys()->authenticate($token, '10.0.0.1')->is($key));

        $secret = substr($token, -43);
        $row = $key->secrets()->sole();
        $this->assertSame(hash('sha256', $secret), $row->hash);
        $this->assertSame(substr($token, -4), $row->last_four);
        $this->assertArrayNotHasKey('hash', $row->toArray());

        // Not in the log either.
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::table('ss_activity')->get()));
        $this->assertStringNotContainsString($row->hash, (string) json_encode(DB::table('ss_activity')->get()));
    }

    public function test_a_wrong_secret_an_unknown_id_and_nonsense_get_one_answer()
    {
        $token = $this->token(User::factory()->create());

        $messages = array_map(fn (string $wrong) => $this->assertRejected('key_invalid', $wrong)->getMessage(), [
            $this->wrongSecret($token),
            'ssk_'.str_repeat('0', 12).substr($token, -43),
            "{$token}\n",
            strtr($token, ['ssk_' => 'SSK_']),
            '',
        ]);

        $this->assertCount(1, array_unique($messages));
    }

    public function test_a_key_is_unknown_on_another_site()
    {
        $token = $this->token(User::factory()->create());

        $this->asSite($this->makeSite('other.test'));

        $this->assertSame(0, ApiKey::query()->count());
        $this->assertRejected('key_invalid', $token);
    }

    public function test_revoking_works_from_the_next_request_and_keeps_the_name()
    {
        $admin = User::factory()->create();
        ['key' => $key, 'token' => $token] = $this->keys()->create($admin, 'Booking form', [Ability::MEDIA_VIEW], []);

        $this->keys()->revoke($key, $admin);

        $this->assertRejected('key_revoked', $token);
        $this->assertFalse($key->grants()->allows(Ability::MEDIA_VIEW));
        $this->assertSame('Booking form', User::query()->findOrFail($key->user_id)->name);
        // Only whoever has the secret is told that the key existed.
        $this->assertRejected('key_invalid', $this->wrongSecret($token));
    }

    public function test_an_expired_key_is_refused()
    {
        $token = $this->keys()->create(User::factory()->create(), 'Trial', [], [], now()->addDay())['token'];

        $this->keys()->authenticate($token, '10.0.0.1');
        $this->travel(25)->hours();

        $this->assertSame(['expired_at'], array_keys($this->assertRejected('key_expired', $token)->details));
    }

    public function test_rotating_leaves_the_old_secret_for_as_long_as_was_picked()
    {
        $admin = User::factory()->create();
        ['key' => $key, 'token' => $first] = $this->keys()->create($admin, 'Booking form', [], []);

        $second = $this->keys()->rotate($key, $admin, 60);
        $this->keys()->authenticate($first, '10.0.0.1');
        $this->keys()->authenticate($second, '10.0.0.1');

        // Never more than two, so rotating again ends the oldest at once.
        $third = $this->keys()->rotate($key, $admin, 60);
        $this->assertRejected('key_revoked', $first);
        $this->keys()->authenticate($second, '10.0.0.1');
        $this->travel(61)->minutes();
        $this->assertRejected('key_revoked', $second);

        $fourth = $this->keys()->rotate($key, $admin);
        $this->assertRejected('key_revoked', $third);
        $this->keys()->authenticate($fourth, '10.0.0.1');
    }

    public function test_the_last_use_is_written_at_most_once_in_five_minutes()
    {
        $this->freezeSecond();
        $token = $this->token(User::factory()->create());
        $start = now();

        $this->keys()->authenticate($token, '10.0.0.1');
        $this->travel(4)->minutes();
        $this->keys()->authenticate($token, '10.0.0.1');
        $this->assertTrue(ApiKeySecret::query()->sole()->last_used_at->equalTo($start));

        $this->travel(1)->minutes();
        $this->keys()->authenticate($token, '10.0.0.1');
        $this->assertTrue(ApiKeySecret::query()->sole()->last_used_at->equalTo(now()));
    }

    public function test_failed_attempts_are_limited_without_locking_out_other_keys()
    {
        $admin = User::factory()->create();
        $guessed = $this->token($admin);
        $other = $this->token($admin, name: 'Other app');
        $wrong = $this->wrongSecret($guessed);

        for ($i = 0; $i < ApiKeys::ATTEMPTS; $i++) {
            $this->assertRejected('key_invalid', $wrong);
        }

        // Even the right secret waits now, or a guess would still be answered.
        $refusal = $this->assertRejected('rate_limited', $guessed);
        $this->assertSame(429, $refusal->getStatusCode());
        $this->assertGreaterThan(0, $refusal->getHeaders()['Retry-After']);

        $this->keys()->authenticate($other, '10.0.0.1');
        $this->keys()->authenticate($guessed, '10.0.0.2');

        $this->travel(61)->seconds();
        $this->keys()->authenticate($guessed, '10.0.0.1');
    }

    public function test_a_person_gives_a_key_only_what_they_hold_limits_included()
    {
        $posts = $this->model('posts');
        $pages = $this->model('pages');
        $writer = $this->person([Ability::MEDIA_VIEW], [$posts->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE_OWN, Ability::ENTRIES_PUBLISH]]);
        $viewer = $this->person([Ability::ENTRIES_VIEW, Ability::KEYS_CREATE]);

        $this->assertSame([Ability::MEDIA_VIEW], $this->keys()->givable($writer));
        $this->assertEqualsCanonicalizing([
            Ability::ENTRIES_VIEW,
            KeyAbility::ENTRIES_VIEW_PUBLISHED,
            Ability::ENTRIES_CREATE,
            Ability::ENTRIES_UPDATE_OWN,
            Ability::ENTRIES_PUBLISH,
        ], $this->keys()->givable($writer, $posts->id));
        $this->assertSame([], $this->keys()->givable($writer, $pages->id));
        $this->assertEqualsCanonicalizing([Ability::ENTRIES_VIEW, KeyAbility::ENTRIES_VIEW_PUBLISHED], $this->keys()->givable($viewer, $pages->id));

        $this->assertFalse($this->keys()->exceeds($writer, [Ability::MEDIA_VIEW], [$posts->id => [Ability::ENTRIES_UPDATE_OWN]]));
        $this->assertTrue($this->keys()->exceeds($writer, [Ability::MEDIA_DELETE], []));
        $this->assertTrue($this->keys()->exceeds($writer, [], [$posts->id => [Ability::ENTRIES_UPDATE]]));
        $this->assertTrue($this->keys()->exceeds($writer, [], [$pages->id => [Ability::ENTRIES_VIEW]]));
        $this->assertTrue($this->keys()->exceeds($viewer, [], [$posts->id => [Ability::ENTRIES_PUBLISH]]));
    }

    public function test_nobody_can_give_a_key_power_over_people_roles_models_or_keys()
    {
        $posts = $this->model('posts');
        $owner = User::factory()->installOwner()->create();
        $keyOnly = [...array_keys(KeyAbility::files()), ...array_keys(KeyAbility::entries())];

        $this->assertEqualsCanonicalizing($keyOnly, [...$this->keys()->givable($owner), ...$this->keys()->givable($owner, $posts->id)]);

        foreach ([Ability::USERS_INVITE, Ability::ROLES_UPDATE, Ability::MODELS_UPDATE, Ability::SITE_UPDATE, Ability::KEYS_CREATE] as $ability) {
            $this->assertTrue($this->keys()->exceeds($owner, [$ability], []));
            $this->assertTrue($this->keys()->exceeds($owner, [], [$posts->id => [$ability]]));
        }

        // Rows that got there some other way give the key nothing.
        $key = $this->keys()->create($owner, 'Odd', [], [])['key'];
        $key->role->syncAbilities([Ability::KEYS_CREATE, Ability::ENTRIES_DELETE]);
        $key->role->syncModelAbilities([$posts->id => [Ability::MODELS_UPDATE]]);
        $grants = $key->refresh()->grants();
        $this->assertFalse($grants->allows(Ability::KEYS_CREATE));
        $this->assertFalse($grants->allows(Ability::ENTRIES_DELETE, $posts->id));
        $this->assertFalse($grants->allows(Ability::MODELS_UPDATE, $posts->id));
    }

    public function test_only_someone_who_holds_everything_a_key_does_may_change_it()
    {
        $posts = $this->model('posts');
        $admin = User::factory()->create();
        $key = $this->keys()->create($admin, 'Importer', [Ability::MEDIA_UPLOAD], [$posts->id => [Ability::ENTRIES_CREATE]])['key'];

        $this->assertTrue($this->keys()->mayChange($admin, $key));
        $this->assertTrue($this->keys()->mayChange($this->person([Ability::MEDIA_UPLOAD, Ability::ENTRIES_CREATE]), $key));
        $this->assertFalse($this->keys()->mayChange($this->person([Ability::ENTRIES_CREATE]), $key));

        $this->keys()->revoke($key, $admin);
        $this->assertFalse($this->keys()->mayChange($admin, $key));
    }

    public function test_every_change_is_in_the_activity_log()
    {
        $posts = $this->model('posts');
        $admin = User::factory()->create(['name' => 'Rina']);
        $key = $this->keys()->create($admin, 'Importer', [], [$posts->id => [Ability::ENTRIES_CREATE]])['key'];
        $this->keys()->update($key, $admin, 'Importer', [], [$posts->id => [Ability::ENTRIES_CREATE]]);
        $this->keys()->update($key, $admin, 'Shop import', [Ability::MEDIA_VIEW], [$posts->id => [Ability::ENTRIES_CREATE, Ability::ENTRIES_PUBLISH]]);
        $this->keys()->rotate($key, $admin, 60);
        $this->keys()->revoke($key, $admin);

        $rows = Activity::query()->where('subject_type', 'api_key')->orderBy('id')->get();
        $this->assertSame([
            ActivityAction::KEY_CREATED, ActivityAction::KEY_UPDATED, ActivityAction::KEY_ROTATED, ActivityAction::KEY_REVOKED,
        ], $rows->pluck('action')->all());
        $this->assertSame(['Rina'], $rows->pluck('actor_name')->unique()->all());
        $this->assertSame('Shop import', $rows->last()->subject_label);
        $this->assertSame(['added Create entries on Posts'], ActivityDescriber::details($rows[0]));
        $this->assertSame([
            'renamed from Importer',
            'added See and pick files',
            'added Publish and unpublish the entries they may create or edit on Posts',
        ], ActivityDescriber::details($rows[1]));
        $this->assertSame(['the old secret works for another 1 hour'], ActivityDescriber::details($rows[2]));
    }

    public function test_the_role_row_of_a_key_is_offered_to_nobody()
    {
        $this->token(User::factory()->create());

        $this->assertSame(1, Role::query()->where('is_api_key', true)->count());
        $this->assertSame(0, Role::available()->where('is_api_key', true)->count());
    }

    public function test_it_names_the_working_keys_a_person_made_or_was_shown()
    {
        $sam = User::factory()->create();
        $rina = User::factory()->create();
        $known = fn (User $user) => $this->keys()->knownTo([$user->id])->pluck('name')->all();
        $one = $this->keys()->create($sam, 'One', [], [])['key'];
        $two = $this->keys()->create($sam, 'Two', [], [])['key'];
        $this->assertSame(['One', 'Two'], $known($sam));
        $this->assertSame([], $known($rina));

        $this->keys()->revoke($two, $sam);
        $this->keys()->rotate($one, $rina, 60);
        $this->assertSame(['One'], $known($sam));
        $this->assertSame(['One'], $known($rina));

        // Shown a secret that has stopped, and not the maker.
        $this->keys()->rotate($one, $sam);
        $this->assertSame([], $known($rina));
    }
}
