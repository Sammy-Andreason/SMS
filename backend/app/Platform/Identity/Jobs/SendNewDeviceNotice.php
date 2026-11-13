<?php

declare(strict_types=1);

namespace App\Platform\Identity\Jobs;

use App\Platform\Identity\ContactDirectory;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Mail\NewDeviceMail;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Models\School;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * A device the user has not used before just signed in. Tells the user's other verified identifiers and, for
 * each guardian record the user is bound to, that record's other contact (the one the binding did not match
 * on). Reads only the bound records themselves, so a co-guardian is never told. Encrypted in the queue table:
 * it carries contacts. The
 * notice never contains the device name: that is text the person signing in chose, and this message goes to
 * the real owner. Push to the user's other devices waits for FCM.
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

    public function handle(ContactDirectory $directory, CurrentSchool $current, SmsSender $sms): void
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

        foreach ($this->guardianSchools($directory, $user) as $school) {
            foreach ($current->run($school, fn (): array => $this->otherGuardianContacts()) as [$type, $value]) {
                $recipients[$type->value.'|'.$value] = [$type, $value];
            }
        }

        unset($recipients[$this->usedType->value.'|'.$this->usedValue]);

        foreach ($recipients as [$type, $value]) {
            match ($type) {
                // Sent directly: this job is already the queued unit; the Mailable is never queued itself.
                IdentifierType::Email => Mail::to($value)->send(new NewDeviceMail($this->signedInAt)),
                IdentifierType::Phone => $sms->send($value, __('auth.new_device_sms', ['time' => $this->signedInAt])),
            };
        }
    }

    /**
     * @return list<School>
     */
    private function guardianSchools(ContactDirectory $directory, User $user): array
    {
        $ids = [];

        foreach ($directory->schoolsFor($user) as $row) {
            if ($row['kind'] === SubjectKind::Guardian) {
                $ids[$row['school_id']] = true;
            }
        }

        return $ids === [] ? [] : array_values(School::query()->whereKey(array_keys($ids))->orderBy('id')->get()->all());
    }

    /**
     * In the current school: for each guardian record bound to this user, the contact it was not matched on.
     *
     * @return list<array{0: IdentifierType, 1: string}>
     */
    private function otherGuardianContacts(): array
    {
        $guardians = SubjectKind::Guardian->table();

        $rows = DB::table('school_logins')
            ->join($guardians, function (JoinClause $join) use ($guardians): void {
                $join->on("{$guardians}.id", '=', 'school_logins.guardian_id')->on("{$guardians}.school_id", '=', 'school_logins.school_id');
            })
            ->where('school_logins.user_id', $this->userId)
            ->where('school_logins.subject_kind', SubjectKind::Guardian->value)
            ->orderBy("{$guardians}.id")
            ->get(['school_logins.matched_on', "{$guardians}.email", "{$guardians}.phone"]);

        $contacts = [];

        foreach ($rows as $row) {
            $other = ($row->matched_on ?? null) === IdentifierType::Email->value ? IdentifierType::Phone : IdentifierType::Email;
            $value = $row->{$other->value} ?? null;

            if (is_string($value) && $value !== '') {
                $contacts[] = [$other, $value];
            }
        }

        return $contacts;
    }
}
