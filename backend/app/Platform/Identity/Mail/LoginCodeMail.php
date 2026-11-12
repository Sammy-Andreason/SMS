<?php

declare(strict_types=1);

namespace App\Platform\Identity\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Never queued itself; `SendLoginCode` sends it. */
final class LoginCodeMail extends Mailable
{
    public function __construct(public readonly string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('auth.mail_subject'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.login-code');
    }
}
