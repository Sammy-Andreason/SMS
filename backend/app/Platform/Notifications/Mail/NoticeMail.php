<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A notice the Notifier emails, as plain text. Never queued itself; SendEmailDelivery sends it. It is sent from the
 * configured address (mail.from); the caller sets only the subject, a fixed line, and the text. No Reply-To and no
 * other header comes from the caller, so nothing a visitor typed reaches a header.
 */
final class NoticeMail extends Mailable
{
    public function __construct(public readonly string $noticeSubject, public readonly string $text) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->noticeSubject);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.notice');
    }
}
