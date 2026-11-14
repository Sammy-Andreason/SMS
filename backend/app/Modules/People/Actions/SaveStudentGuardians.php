<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\GuardianReuse;
use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\NestedFieldError;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\Phone;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Saves a student's guardians by slot, Father, Mother and Guardian (owner decision O22), in one transaction: for
 * each slot given, the guardian already in that slot is updated (SaveGuardian), or else one is created or reused
 * (SaveGuardian matches this school's guardians by phone, email or CID) and linked into the slot (LinkGuardian).
 * A slot not given is left as it is: there is no unlinking here.
 *
 * One person is in one slot: contacts or a CID matching the guardian of another of the student's slots (stored,
 * or saved earlier in this call) are refused on that field (people.guardian.same_as_other_slot).
 *
 * Owner decision O8: with $reuse Ask (the default), a reused guardian is linked only when $confirmed names it for
 * that slot; otherwise the save is refused with GuardianReuseToConfirm (who it is, for the screen to ask), and
 * nothing is kept. With Accept (the import) it is linked without asking. $primary is the
 * slot of the student's primary guardian (one per student; null leaves it as it is).
 *
 * Each slot's fields are SaveGuardian's, plus relationship (LinkGuardian's; the Guardian slot's). Refusals are
 * NestedFieldErrors on `guardians.{slot}.{field}`.
 */
final readonly class SaveStudentGuardians
{
    public function __construct(
        private CurrentSchool $current,
        private SaveGuardian $saveGuardian,
        private LinkGuardian $linkGuardian,
    ) {}

    /**
     * @param  array<array-key, mixed>  $slots  slot (a GuardianRole value) => that guardian's fields
     * @param  array<array-key, mixed>  $confirmed  slot => the id of the school's guardian the user agreed to link
     * @return array<string, Guardian> slot => the guardian now in it
     */
    public function handle(Student $student, array $slots, ?string $primary = null, array $confirmed = [], GuardianReuse $reuse = GuardianReuse::Ask): array
    {
        $this->current->require();

        $parsed = [];
        foreach ($slots as $slot => $fields) {
            $role = is_string($slot) ? GuardianRole::tryFrom($slot) : null;

            if ($role === null || ! is_array($fields)) {
                throw new FieldError('guardians', 'people.guardian.slot_invalid');
            }

            $parsed[] = [$role, $fields];
        }

        if ($primary !== null && GuardianRole::tryFrom($primary) === null) {
            throw new FieldError('guardians', 'people.guardian.slot_invalid');
        }

        return Transactions::run(function () use ($student, $parsed, $primary, $confirmed, $reuse): array {
            // Who is in each slot, as stored (one read); then who holds each, as saved by this call.
            $inSlots = GuardianStudent::query()->where('student_id', $student->id)->whereNotNull('role')->with('guardian')->get()
                ->keyBy('role')->map(fn (GuardianStudent $link): ?Guardian => $link->guardian);
            $holders = [];
            foreach ($inSlots as $slot => $guardian) {
                if ($guardian !== null) {
                    $holders[(string) $slot] = $guardian->id;
                }
            }

            $saved = [];
            foreach ($parsed as [$role, $fields]) {
                $saved[$role->value] = $this->saveSlot($student, $role, $fields, $inSlots->get($role->value), $primary, $reuse === GuardianReuse::Accept ? true : ($confirmed[$role->value] ?? null), $holders);
                $holders[$role->value] = $saved[$role->value]->id;
            }

            return $saved;
        });
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  Guardian|null  $inSlot  the guardian stored in this slot, if any
     * @param  array<string, string>  $holders  slot => the guardian in it (stored, or saved earlier in this call)
     * @param  mixed  $confirmed  the guardian id agreed to for this slot, or true when any reuse is accepted
     */
    private function saveSlot(Student $student, GuardianRole $role, array $fields, ?Guardian $inSlot, ?string $primary, mixed $confirmed, array $holders): Guardian
    {
        $relationship = $fields['relationship'] ?? null;
        unset($fields['relationship']);
        // SaveGuardian's fields, keyed by name as it takes them.
        $data = [];
        foreach ($fields as $key => $value) {
            $data[(string) $key] = $value;
        }

        return NestedFieldError::within('guardians.'.$role->value, function () use ($student, $role, $data, $inSlot, $holders, $confirmed, $primary, $relationship): Guardian {
            $guardian = $this->saveGuardian->handle($data, $inSlot);

            // The contacts or CID given belong to the person in another of this student's slots (a slot filled in
            // twice): not a sibling's parent to ask about, a mistake to correct on this slot.
            $otherSlots = array_diff_key($holders, [$role->value => true]);
            if ($inSlot === null && in_array($guardian->id, $otherSlots, true)) {
                throw new FieldError(self::matchedField($data, $guardian), 'people.guardian.same_as_other_slot');
            }

            // Owner decision O8: a guardian the school already had (not the one already in this slot) needs a yes.
            if ($inSlot === null && ! $guardian->wasRecentlyCreated && $confirmed !== true && $confirmed !== $guardian->id) {
                throw GuardianReuseToConfirm::of($role, $guardian);
            }

            $this->linkGuardian->handle(
                $guardian,
                $student,
                $primary === null ? null : $primary === $role->value,
                $role,
                is_string($relationship) ? $relationship : null,
            );

            return $guardian;
        });
    }

    /**
     * The given field that matched $guardian: the phone, else the email, else the CID.
     *
     * @param  array<string, mixed>  $data
     */
    private static function matchedField(array $data, Guardian $guardian): string
    {
        $phone = $data['phone'] ?? null;
        $email = $data['email'] ?? null;

        return match (true) {
            is_string($phone) && $phone !== '' && Phone::normalize($phone) === $guardian->phone => 'phone',
            is_string($email) && $email !== '' && Identifier::normalizeEmail($email) === $guardian->email => 'email',
            default => 'cid',
        };
    }
}
