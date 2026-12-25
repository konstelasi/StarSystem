<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityAction;
use App\Activity\InstallLog;
use App\Http\Controllers\Controller;
use App\Mail\MailSetup;
use App\Mail\StoredMailSettings;
use App\Mail\TestMessage;
use App\Models\MailSetting;
use App\Models\User;
use App\Sites\CurrentSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The install's mail server, for an owner who can't edit `.env`. The saved
 * password is never sent back to the browser.
 */
class MailController extends Controller
{
    public function __construct(
        private readonly StoredMailSettings $stored,
        private readonly InstallLog $log,
    ) {}

    public function edit(Request $request): Response
    {
        $row = MailSetting::query()->first();
        $configured = MailSetup::configured();

        return Inertia::render('admin/Mail', [
            // Where the settings in use come from: this page, `.env`, or nowhere.
            'source' => $row !== null ? 'page' : ($configured ? 'env' : 'none'),
            'settings' => $row === null ? null : [
                'host' => $row->host,
                'port' => $row->port,
                'security' => $row->security,
                'username' => $row->username,
                'from_address' => $row->from_address,
                'from_name' => $row->from_name,
            ],
            'hasPassword' => ($row?->getRawOriginal('password') ?? null) !== null,
            'testAddress' => $request->user()->email,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._:\[\]-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'security' => ['required', Rule::in([MailSetting::SECURITY_NONE, MailSetting::SECURITY_STARTTLS, MailSetting::SECURITY_TLS])],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'from_address' => ['required', 'string', 'email', 'max:255'],
            'from_name' => ['required', 'string', 'max:100', 'not_regex:/[\r\n]/'],
        ], ['host.regex' => 'Type the server name only, such as mail.example.com.']);

        $row = MailSetting::query()->first() ?? new MailSetting;
        $username = $data['username'] ?? null;
        $password = $data['password'] ?? null;

        if ($username === null) {
            $row->password = null;
        } elseif ($password !== null) {
            $row->password = $password;
        } elseif ($row->getRawOriginal('password') !== null && ($row->host !== $data['host'] || $row->username !== $username)) {
            // A kept password must not follow to a server it wasn't typed for.
            throw ValidationException::withMessages(['password' => 'Type the password again, because the server or user name changed.']);
        }

        $row->fill([
            'host' => $data['host'],
            'port' => (int) $data['port'],
            'security' => $data['security'],
            'username' => $username,
            'from_address' => $data['from_address'],
            'from_name' => $data['from_name'],
        ])->save();

        $this->stored->reload();
        $this->log->record(ActivityAction::INSTALL_MAIL_CHANGED, $data['host']);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Mail settings saved. Send a test email to check them.']);

        return to_route('admin.mail');
    }

    /**
     * Forgets the settings saved here, so `.env` decides again.
     */
    public function destroy(): RedirectResponse
    {
        if (MailSetting::query()->delete() > 0) {
            $this->log->record(ActivityAction::INSTALL_MAIL_REMOVED);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'The saved mail settings were removed.']);

        return to_route('admin.mail');
    }

    public function test(Request $request, CurrentSite $site): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! MailSetup::configured()) {
            throw ValidationException::withMessages(['test' => 'Save your mail server settings first.']);
        }

        try {
            Mail::to($user->email)->send(new TestMessage($site->get()->name));
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['test' => 'The test email was not sent. The mail server said: '.$this->readable($e)]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "A test email was sent to {$user->email}."]);

        return to_route('admin.mail');
    }

    /**
     * The transport's own words, shortened, with the password taken out in
     * case a server echoes it back.
     */
    private function readable(Throwable $e): string
    {
        $message = $e->getMessage();
        $password = (string) config('mail.mailers.smtp.password');

        if ($password !== '') {
            $message = str_replace([$password, base64_encode($password)], '(password)', $message);
        }

        return Str::limit(Str::squish($message), 300);
    }
}
