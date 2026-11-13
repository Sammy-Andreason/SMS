<?php

declare(strict_types=1);

namespace App\Platform\Identity\Jobs;

use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Mail\LoginCodeMail;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\Queues;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Mail;

/** Delivers a login code. Encrypted in the queue table, because it carries the plain code. */
final class SendLoginCode extends PlatformJob implements ShouldBeEncrypted
{
    public function __construct(
        public readonly IdentifierType $type,
        public readonly string $value,
        public readonly string $code,
    ) {
        parent::__construct();
        $this->onQueue(Queues::NOTIFICATIONS);
    }

    public function handle(SmsSender $sms): void
    {
        if ($this->type === IdentifierType::Email) {
            self::assertMailIsDelivered();
        }

        match ($this->type) {
            // Sent directly: this job is already the queued unit; the Mailable is never queued itself.
            IdentifierType::Email => Mail::to($this->value)->send(new LoginCodeMail($this->code)),
            IdentifierType::Phone => $sms->send($this->value, __('auth.sms_code', ['code' => $this->code])),
        };
    }

    /**
     * The log and array mailers deliver nothing and keep the message, so in production they would put live login
     * codes in storage/logs and leave everyone unable to sign in (.env.example ships MAIL_MAILER=log). The same
     * rule as the log SMS driver (AppServiceProvider).
     */
    private static function assertMailIsDelivered(): void
    {
        $mailer = config('mail.default');

        if (app()->isProduction() && in_array($mailer, ['log', 'array'], true)) {
            throw new \RuntimeException("The [{$mailer}] mailer cannot be used in production; configure a real mail service.");
        }
    }
}
