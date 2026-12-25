<?php

namespace Tests\Feature\Admin;

use App\Mail\MailSetup;
use App\Mail\StoredMailSettings;
use App\Mail\TestMessage;
use App\Models\MailSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MailControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->installOwner()->create();
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_only_the_install_owner_can_reach_the_mail_page(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.mail'))->assertForbidden();
        $this->put(route('admin.mail.update'), $this->settings())->assertForbidden();
        $this->delete(route('admin.mail.destroy'))->assertForbidden();
        $this->post(route('admin.mail.test'))->assertForbidden();
    }

    public function test_the_password_is_stored_encrypted_and_never_sent_back(): void
    {
        $this->put(route('admin.mail.update'), $this->settings())->assertRedirect(route('admin.mail'));

        $this->assertNotSame('s3cret-value', DB::table('ss_mail_settings')->value('password'));
        $this->assertSame('s3cret-value', MailSetting::query()->first()?->password);

        $this->get(route('admin.mail'))
            ->assertDontSee('s3cret-value')
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Mail')
                ->where('source', 'page')
                ->where('hasPassword', true)
                ->missing('settings.password'));
    }

    public function test_an_empty_password_keeps_the_saved_one_only_for_the_same_server(): void
    {
        $this->put(route('admin.mail.update'), $this->settings());

        $this->put(route('admin.mail.update'), $this->settings(['password' => '', 'port' => 465, 'security' => 'ssl']))
            ->assertSessionHasNoErrors();
        $this->assertSame('s3cret-value', MailSetting::query()->first()?->password);

        $this->put(route('admin.mail.update'), $this->settings(['password' => '', 'host' => 'elsewhere.example']))
            ->assertSessionHasErrors('password');
        $this->assertSame('mail.example.com', MailSetting::query()->first()?->host);
    }

    public function test_saved_settings_win_over_the_environment(): void
    {
        config(['mail.default' => 'log']);
        MailSetting::query()->create($this->settings());
        app()->forgetInstance(StoredMailSettings::class);

        $this->assertTrue(MailSetup::configured());
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('mail.example.com', config('mail.mailers.smtp.host'));
        $this->assertTrue(config('mail.mailers.smtp.require_tls'));
        $this->assertSame('cms@example.com', config('mail.from.address'));
    }

    public function test_a_test_email_goes_to_the_owner(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $this->post(route('admin.mail.test'))->assertSessionHasNoErrors();

        Mail::assertSent(TestMessage::class, fn (TestMessage $mail) => $mail->hasTo($this->owner->email));
    }

    public function test_a_failed_test_email_says_why(): void
    {
        // Nothing listens on port 1, so the connection is refused at once.
        $this->put(route('admin.mail.update'), $this->settings(['host' => '127.0.0.1', 'port' => 1, 'security' => 'none']));

        $this->post(route('admin.mail.test'))->assertSessionHasErrors('test');

        $this->assertStringContainsString('The mail server said:', session('errors')->first('test'));
    }

    public function test_a_test_email_needs_a_mail_server(): void
    {
        config(['mail.default' => 'log']);

        $this->post(route('admin.mail.test'))->assertSessionHasErrors('test');
    }

    public function test_the_settings_can_be_removed(): void
    {
        $this->put(route('admin.mail.update'), $this->settings());

        $this->delete(route('admin.mail.destroy'))->assertRedirect(route('admin.mail'));

        $this->assertSame(0, MailSetting::query()->count());
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function settings(array $change = []): array
    {
        return [
            'host' => 'mail.example.com',
            'port' => 587,
            'security' => 'tls',
            'username' => 'cms@example.com',
            'password' => 's3cret-value',
            'from_address' => 'cms@example.com',
            'from_name' => 'Toko',
            ...$change,
        ];
    }
}
