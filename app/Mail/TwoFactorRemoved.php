<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells a person that the install owner turned their two-factor sign-in off,
 * so a misuse of that power doesn't stay hidden from them.
 */
class TwoFactorRemoved extends Mailable
{
    use EscapesMarkdown;

    public function __construct(
        public readonly string $siteName,
        public readonly CarbonInterface $at,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Two-factor sign-in was turned off for your {$this->siteName} account");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.two-factor-removed', with: [
            'site' => $this->plain($this->siteName),
            'when' => $this->at->utc()->format('j F Y, H:i').' UTC',
        ]);
    }
}
