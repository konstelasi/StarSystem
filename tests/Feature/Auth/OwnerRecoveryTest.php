<?php

namespace Tests\Feature\Auth;

use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\User;
use App\Security\RecoveryFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OwnerRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'A-new-Passw0rd-for-tests';

    private User $owner;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->installOwner()->withTwoFactor()->create();

        // Not storage/app, so a test never leaves a recovery file behind.
        $this->folder = sys_get_temp_dir().'/starsystem-recovery-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->app->instance(RecoveryFile::class, new RecoveryFile($this->folder));
    }

    protected function tearDown(): void
    {
        @unlink($this->folder.'/'.RecoveryFile::NAME);
        @rmdir($this->folder);

        parent::tearDown();
    }

    public function test_the_page_shows_a_long_value_and_names_no_account(): void
    {
        $response = $this->get(route('owner-recovery'));

        $value = $this->shown();
        $this->assertGreaterThanOrEqual(32, strlen($value));
        $response->assertDontSee($this->owner->email);
        $response->assertInertia(fn (Assert $page) => $page->where('email', null));
    }

    public function test_the_right_file_lets_the_owner_set_a_password_once(): void
    {
        DB::table('password_reset_tokens')->insert(['email' => $this->owner->email, 'token' => 'x', 'created_at' => now()]);
        $this->get(route('owner-recovery'));
        $value = $this->shown();
        $this->write("  {$value}\r\n");

        $this->get(route('owner-recovery'))->assertInertia(fn (Assert $page) => $page->where('email', $this->owner->email));

        $this->post(route('owner-recovery.store'), $this->passwords())->assertRedirect(route('owner-recovery'));

        $this->owner->refresh();
        $this->assertTrue(Hash::check(self::PASSWORD, $this->owner->password));
        $this->assertNull($this->owner->two_factor_secret);
        $this->assertNull($this->owner->two_factor_recovery_codes);
        $this->assertSame(1, $this->owner->session_epoch);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertFileDoesNotExist($this->folder.'/'.RecoveryFile::NAME);

        $row = Activity::withoutGlobalScopes()->whereNull('tenant_id')->sole();
        $this->assertSame(ActivityAction::INSTALL_RECOVERY_USED, $row->action);
        $this->assertStringNotContainsString($value, (string) json_encode($row->getAttributes()));

        // The same value, written again, is spent.
        $this->write($value);
        $this->withSession(['owner_recovery' => ['value' => $value, 'shown_at' => now()->getTimestamp()]])
            ->post(route('owner-recovery.store'), $this->passwords('Another-Passw0rd-entirely'))
            ->assertSessionHasErrors('file');
        $this->assertTrue(Hash::check(self::PASSWORD, $this->owner->refresh()->password));
    }

    public function test_nothing_changes_without_a_matching_file(): void
    {
        $this->post(route('owner-recovery.store'), $this->passwords())->assertSessionHasErrors('file');

        $this->get(route('owner-recovery'));
        $value = $this->shown();

        foreach ([null, 'something-else', $value.'x', "{$value}\nand more"] as $contents) {
            if ($contents !== null) {
                $this->write($contents);
            }

            $this->post(route('owner-recovery.check'))->assertSessionHasErrors('file');
            $this->post(route('owner-recovery.store'), $this->passwords())->assertSessionHasErrors('file');
        }

        $this->assertNotNull($this->owner->refresh()->two_factor_secret);
        $this->assertFalse(Hash::check(self::PASSWORD, $this->owner->password));
    }

    public function test_another_browser_cannot_use_the_file(): void
    {
        $this->get(route('owner-recovery'));
        $this->write($this->shown());

        $this->flushSession();

        $this->post(route('owner-recovery.store'), $this->passwords())->assertSessionHasErrors('file');
        $this->get(route('owner-recovery'))->assertInertia(fn (Assert $page) => $page->where('email', null));
    }

    public function test_the_value_expires_after_half_an_hour(): void
    {
        $this->get(route('owner-recovery'));
        $this->write($this->shown());

        $this->travel(31)->minutes();

        $this->post(route('owner-recovery.store'), $this->passwords())->assertSessionHasErrors('file');
    }

    public function test_a_weak_or_mistyped_password_spends_nothing(): void
    {
        $this->get(route('owner-recovery'));
        $this->write($this->shown());

        $this->post(route('owner-recovery.store'), ['password' => self::PASSWORD, 'password_confirmation' => 'different'])
            ->assertSessionHasErrors('password');

        $this->post(route('owner-recovery.store'), $this->passwords())->assertSessionHasNoErrors();
    }

    public function test_attempts_are_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('owner-recovery.check'));
        }

        $this->post(route('owner-recovery.check'))->assertTooManyRequests();
    }

    public function test_a_session_from_before_is_signed_out(): void
    {
        $this->actingAs($this->owner);
        $this->owner->forceFill(['session_epoch' => 1])->save();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function shown(): string
    {
        return session('owner_recovery')['value'];
    }

    private function write(string $contents): void
    {
        file_put_contents($this->folder.'/'.RecoveryFile::NAME, $contents);
    }

    /**
     * @return array<string, string>
     */
    private function passwords(string $password = self::PASSWORD): array
    {
        return ['password' => $password, 'password_confirmation' => $password];
    }
}
