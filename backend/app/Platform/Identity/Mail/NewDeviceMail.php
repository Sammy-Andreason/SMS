<?php

declare(strict_types=1);

namespace App\Platform\Identity\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Never queued itself; `SendNewDeviceNotice` sends it. */
final class NewDeviceMail extends Mailable
{
    /** @param  string  $signedInAt  e.g. "2026-11-13 08:05 UTC" */
    public function __construct(public readonly string $signedInAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('auth.new_device_subject'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.new-device');
    }
}
