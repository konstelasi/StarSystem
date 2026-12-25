<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * What the "Send a test email" button on the Mail page sends.
 */
class TestMessage extends Mailable
{
    use EscapesMarkdown;

    public function __construct(public readonly string $siteName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Test email from {$this->siteName}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.test-message', with: [
            'site' => $this->plain($this->siteName),
        ]);
    }
}
