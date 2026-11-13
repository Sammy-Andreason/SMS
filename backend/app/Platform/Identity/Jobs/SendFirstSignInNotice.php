<?php

declare(strict_types=1);

namespace App\Platform\Identity\Jobs;

use App\Platform\Identity\BoundRecordContacts;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Mail\NewDeviceMail;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\Queues;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Mail;

/**
 * A user signed in for the first time ever (owner decision 2026-11-13, ARCHITECTURE 3.12). Emails the other
 * contact on each guardian or staff record the sign-in bound, so the wrong holder of a recycled number on a
 * never-used record is noticed. Email only: it never sends a text, so it costs nothing. It reads only the bound
 * records, so a co-guardian is never told. The wording is the new-device notice's: the time, and never the
 * device name. Encrypted in the queue table: it carries a contact.
 */
final class SendFirstSignInNotice extends PlatformJob implements ShouldBeEncrypted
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

    public function handle(BoundRecordContacts $contacts): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        $emails = [];

        foreach ($contacts->others($user, [SubjectKind::Guardian, SubjectKind::Staff]) as [$type, $value]) {
            if ($type === IdentifierType::Email) {
                $emails[$value] = true;
            }
        }

        if ($this->usedType === IdentifierType::Email) {
            unset($emails[$this->usedValue]);
        }

        foreach (array_keys($emails) as $email) {
            // Sent directly: this job is already the queued unit; the Mailable is never queued itself.
            Mail::to($email)->send(new NewDeviceMail($this->signedInAt));
        }
    }
}
