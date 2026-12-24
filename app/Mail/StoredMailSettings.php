<?php

namespace App\Mail;

use App\Models\MailSetting;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Puts the settings saved on the Mail page over what `.env` says.
 *
 * They are read the first time anything asks for mail and not on boot, so a
 * request that sends nothing costs no query and the scheduled run gets them
 * the same way a web request does.
 */
class StoredMailSettings
{
    private const TIMEOUT_SECONDS = 15;

    private bool $applied = false;

    public function apply(): void
    {
        if ($this->applied) {
            return;
        }

        $this->applied = true;

        try {
            $row = MailSetting::query()->first();

            if ($row === null) {
                return;
            }

            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp' => [
                    'transport' => 'smtp',
                    'scheme' => $row->security === MailSetting::SECURITY_TLS ? 'smtps' : 'smtp',
                    'host' => $row->host,
                    'port' => $row->port,
                    'username' => $row->username,
                    'password' => $row->password,
                    'auto_tls' => $row->security !== MailSetting::SECURITY_NONE,
                    'require_tls' => $row->security === MailSetting::SECURITY_STARTTLS,
                    'timeout' => self::TIMEOUT_SECONDS,
                    'local_domain' => config('mail.mailers.smtp.local_domain'),
                ],
                'mail.from' => ['address' => $row->from_address, 'name' => $row->from_name],
            ]);
        } catch (Throwable $e) {
            // Before the database is set up, mid-update, or with a password
            // the current APP_KEY can't read, `.env` stays in charge.
            report($e);
        }
    }

    /**
     * Reads the row again after it changed, and drops the mailer built from
     * the old one.
     */
    public function reload(): void
    {
        $this->applied = false;
        $this->apply();
        Mail::purge('smtp');
    }
}
