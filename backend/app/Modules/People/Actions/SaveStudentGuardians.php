<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\GuardianChangeToConfirm;
use App\Modules\People\GuardianReuse;
use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\NestedFieldError;
use App\Modules\People\SlotChange;
use App\Modules\People\Support\CidHasher;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\Phone;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Saves a student's guardians by slot, Father, Mother and Guardian (owner decision O22), in one transaction: for
 * each slot given, the guardian already in that slot is updated (SaveGuardian), or else one is created or reused
 * (SaveGuardian matches this school's guardians by phone, email or CID) and linked into the slot (LinkGuardian).
 * Only current links fill a slot (a link ended by UnlinkGuardian left it free). A slot not given is left as it is,
 * unless $whole says the slots given are the student's whole set: then a filled slot left out is refused on its
 * name (people.students.parent_cannot_remove); a parent is taken off with UnlinkGuardian, never by a blank slot.
 *
 * Task 22: a filled slot whose name, phone, email or CID is given changed is never quietly turned into another person
 * (a contact or CID filled in where there was none is a correction).
 * $changes (slot => SlotChange, about the link in the slot) says what the change is: a correction, saved on the
 * guardian as before (whom siblings share), or a replacement: the link in the slot is ended with the reason
 * (UnlinkGuardian) and the slot is then filled as an empty one is, by a new guardian or a confirmed reuse (O8), all in
 * this one transaction. With no answer, or one about a link no longer in the slot, the save is refused with
 * GuardianChangeToConfirm and nothing is kept. A replacement that still carries the old person's phone, email or CID
 * is refused on that field (people.guardian.slot_kept_old_contact), before anything is ended.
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
 *
 * The student's row is locked first (Student::lockForRelatedWrite), before the slots are read, so what is in them
 * cannot change under this save (an unlink or a link of the same student waits).
 */
final readonly class SaveStudentGuardians
{
    public function __construct(
        private CurrentSchool $current,
        private SaveGuardian $saveGuardian,
        private LinkGuardian $linkGuardian,
        private UnlinkGuardian $unlinkGuardian,
    ) {}

    /**
     * @param  array<array-key, mixed>  $slots  slot (a GuardianRole value) => that guardian's fields
     * @param  array<array-key, mixed>  $confirmed  slot => the id of the school's guardian the user agreed to link
     * @param  array<string, SlotChange>  $changes  slot => what a change to its name or contacts is
     * @return array<string, Guardian> slot => the guardian now in it
     */
    public function handle(Student $student, array $slots, ?string $primary = null, array $confirmed = [], GuardianReuse $reuse = GuardianReuse::Ask, array $changes = [], bool $whole = false): array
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

        return Transactions::run(function () use ($student, $parsed, $primary, $confirmed, $reuse, $changes, $whole): array {
            Student::lockForRelatedWrite($student->id);

            // Who is in each slot, as stored (one read, under the lock); then who holds each, as saved by this call.
            $links = [];
            foreach (GuardianStudent::query()->current()->where('student_id', $student->id)->whereNotNull('role')->with('guardian')->get() as $link) {
                if ($link->role !== null && $link->guardian !== null) {
                    $links[$link->role->value] = $link;
                }
            }

            if ($whole) {
                $given = [];
                foreach ($parsed as [$role]) {
                    $given[$role->value] = true;
                }
                $blanked = array_key_first(array_diff_key($links, $given));
                if ($blanked !== null) {
                    throw new FieldError('guardians.'.$blanked.'.name', 'people.students.parent_cannot_remove');
                }
            }

            // A filled slot typed over: a correction, or another person replacing the one in it (ended first).
            foreach ($parsed as [$role, $fields]) {
                $link = $links[$role->value] ?? null;
                if ($link === null || $link->guardian === null || ! self::changesPerson($fields, $link->guardian)) {
                    continue;
                }

                $change = $changes[$role->value] ?? null;
                if ($change === null || $change->linkId !== $link->id) {
                    throw GuardianChangeToConfirm::of($role, $link, $link->guardian);
                }

                if ($change->replaces()) {
                    // The new person cannot keep the old one's phone, email or CID (one guardian per contact, O8):
                    // said plainly here, rather than as a contact mismatch after the old link has ended.
                    $kept = self::keptContact($fields, $link->guardian);
                    if ($kept !== null) {
                        throw NestedFieldError::in('guardians.'.$role->value, new FieldError($kept, 'people.guardian.slot_kept_old_contact', ['name' => $link->guardian->name]));
                    }

                    NestedFieldError::within('guardians.'.$role->value, fn (): GuardianStudent => $this->unlinkGuardian->handle($link, (string) $change->reason));
                    unset($links[$role->value]);
                }
            }

            $holders = array_map(fn (GuardianStudent $link): string => $link->guardian_id, $links);
            $saved = [];
            foreach ($parsed as [$role, $fields]) {
                $saved[$role->value] = $this->saveSlot($student, $role, $fields, ($links[$role->value] ?? null)?->guardian, $primary, $reuse === GuardianReuse::Accept ? true : ($confirmed[$role->value] ?? null), $holders);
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
     * Whether $fields give $guardian another name, or another phone, email or CID than the one stored. Filling in a
     * contact or CID the guardian has none of is a correction, not another person; a blank or unreadable one is no
     * change here (SaveGuardian refuses the unreadable one on its field).
     *
     * @param  array<array-key, mixed>  $fields
     */
    private static function changesPerson(array $fields, Guardian $guardian): bool
    {
        $name = $fields['name'] ?? null;
        if (is_string($name) && trim($name) !== '' && trim($name) !== $guardian->name) {
            return true;
        }

        $phone = $fields['phone'] ?? null;
        $phone = is_string($phone) ? Phone::normalize($phone) : null;
        $email = $fields['email'] ?? null;
        $email = is_string($email) && trim($email) !== '' ? Identifier::normalizeEmail($email) : null;
        $cid = $fields['cid'] ?? null;
        $cid = is_string($cid) && trim($cid) !== '' ? CidHasher::hash($cid) : null;

        return ($phone !== null && $guardian->phone !== null && $phone !== $guardian->phone)
            || ($email !== null && $guardian->email !== null && $email !== $guardian->email)
            || ($cid !== null && $guardian->cid_hash !== null && $cid !== $guardian->cid_hash);
    }

    /**
     * The first of phone, email and CID given in $fields that is still $guardian's, or null.
     *
     * @param  array<array-key, mixed>  $fields
     */
    private static function keptContact(array $fields, Guardian $guardian): ?string
    {
        $phone = $fields['phone'] ?? null;
        $email = $fields['email'] ?? null;
        $cid = $fields['cid'] ?? null;

        return match (true) {
            is_string($phone) && $guardian->phone !== null && Phone::normalize($phone) === $guardian->phone => 'phone',
            is_string($email) && trim($email) !== '' && $guardian->email !== null && Identifier::normalizeEmail($email) === $guardian->email => 'email',
            is_string($cid) && trim($cid) !== '' && $guardian->cid_hash !== null && CidHasher::hash($cid) === $guardian->cid_hash => 'cid',
            default => null,
        };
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
