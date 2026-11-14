<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\NestedFieldError;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * Saves a student's guardians by slot, Father, Mother and Guardian (owner decision O22), in one transaction: for
 * each slot given, the guardian already in that slot is updated (SaveGuardian), or else one is created or reused
 * (SaveGuardian matches this school's guardians by phone, email or CID) and linked into the slot (LinkGuardian).
 * A slot not given is left as it is: there is no unlinking here.
 *
 * Owner decision O8: a reused guardian is linked only when $confirmed names it for that slot; otherwise the save
 * is refused with GuardianReuseToConfirm (who it is, for the screen to ask), and nothing is kept. $primary is the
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
    public function handle(Student $student, array $slots, ?string $primary = null, array $confirmed = []): array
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

        return DB::transaction(function () use ($student, $parsed, $primary, $confirmed): array {
            $saved = [];

            foreach ($parsed as [$role, $fields]) {
                $saved[$role->value] = $this->saveSlot($student, $role, $fields, $primary, $confirmed[$role->value] ?? null);
            }

            return $saved;
        });
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    private function saveSlot(Student $student, GuardianRole $role, array $fields, ?string $primary, mixed $confirmed): Guardian
    {
        $relationship = $fields['relationship'] ?? null;
        unset($fields['relationship']);
        $data = [];
        foreach ($fields as $key => $value) {
            $data[(string) $key] = $value;
        }

        $inSlot = GuardianStudent::query()->where('student_id', $student->id)->where('role', $role)->first()?->guardian;

        try {
            $guardian = $this->saveGuardian->handle($data, $inSlot);

            // Owner decision O8: a guardian the school already had (not the one already in this slot) needs a yes.
            if ($inSlot === null && ! $guardian->wasRecentlyCreated && $confirmed !== $guardian->id) {
                throw GuardianReuseToConfirm::of($role, $guardian);
            }

            $this->linkGuardian->handle(
                $guardian,
                $student,
                $primary === null ? null : $primary === $role->value,
                $role,
                is_string($relationship) ? $relationship : null,
            );
        } catch (GuardianReuseToConfirm $e) {
            throw $e;
        } catch (FieldError $e) {
            throw NestedFieldError::in('guardians.'.$role->value, $e);
        }

        return $guardian;
    }
}
