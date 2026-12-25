<?php

namespace Modules\Frontend\Contact;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells the owner that a visitor wrote, with the visitor's address to reply to.
 * It is plain text, so nothing a stranger typed is read as markup or becomes a
 * link with another address behind it.
 */
class NewMessage extends Mailable
{
    public function __construct(public readonly VisitorMessage $received, public readonly string $siteName) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address($this->received->email, $this->received->name)],
            // A line break in a subject would start another header.
            subject: 'New message from '.preg_replace('/[\r\n]+/', ' ', $this->received->name),
        );
    }

    public function content(): Content
    {
        // Among the core's views, where the code check can see that it exists.
        return new Content(text: 'mail.visitor-message');
    }
}
