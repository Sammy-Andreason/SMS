<?php

declare(strict_types=1);

namespace App\Platform\Identity\Jobs;

use App\Platform\Identity\BoundRecordContacts;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Mail\NewDeviceMail;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Identity\SmsSwitch;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\Queues;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Mail;

/**
 * A device the user has not used before just signed in. Tells the user's other verified identifiers and, for
 * each guardian record the user is bound to, that record's other contact (the one the binding did not match
 * on), by email alone while the platform sends no SMS (SmsSwitch). Reads only the bound records themselves (BoundRecordContacts), so a co-guardian is never told. Encrypted
 * in the queue table: it carries contacts. The notice never contains the device name: that is text the person
 * signing in chose, and this message goes to the real owner. Push to the user's other devices waits for FCM.
 */
final class SendNewDeviceNotice extends PlatformJob implements ShouldBeEncrypted
{
    public function __construct(
        public readonly string $userId,
        public readonly IdentifierType $usedType,
        public readonly string $usedValue,
        /** When the device signed in, already formatted in UTC with the zone shown ("2026-11-13 08:05 UTC"). */
        public readonly string $signedInAt,
    ) {
        parent::__construct();
        $this->onQueue(Queues::NOTIFICATIONS);
    }

    public function handle(BoundRecordContacts $contacts, SmsSender $sms): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        $recipients = [];

        foreach ($user->identifiers()->whereNotNull('verified_at')->get() as $identifier) {
            /** @var UserIdentifier $identifier */
            $recipients[$identifier->type->value.'|'.$identifier->value] = [$identifier->type, $identifier->value];
        }

        foreach ($contacts->others($user, [SubjectKind::Guardian]) as [$type, $value]) {
            $recipients[$type->value.'|'.$value] = [$type, $value];
        }

        unset($recipients[$this->usedType->value.'|'.$this->usedValue]);

        foreach ($recipients as [$type, $value]) {
            if ($type === IdentifierType::Phone && ! SmsSwitch::on()) {
                continue;
            }

            match ($type) {
                // Sent directly: this job is already the queued unit; the Mailable is never queued itself.
                IdentifierType::Email => Mail::to($value)->send(new NewDeviceMail($this->signedInAt)),
                IdentifierType::Phone => $sms->send($value, __('auth.new_device_sms', ['time' => $this->signedInAt])),
            };
        }
    }
}
