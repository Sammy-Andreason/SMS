<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;

/**
 * Whom a student's overdue reminder goes to (design 9.2, D30, as the brief has it; review M1, ruled on the owner's
 * behalf): the guardian marked primary; only when none is marked, the first with a phone of the Father, Mother and
 * Guardian slots in that order, then any link made before the slots existed. A marked primary guardian with no phone
 * gets nothing and nobody else does (the reminder is recorded `skipped_no_phone`): while a primary is marked, a fee
 * SMS never goes to another guardian. The phone goes to the Notifier only (SendFeeReminders builds the Recipient),
 * never to a log.
 *
 * Only current links count (People, Task 22): a parent taken off the student is never reminded about them. When the
 * primary parent is taken off and none is marked again, the student has no primary, so the fallback above applies:
 * the reminder goes to the first other parent with a phone by slot, whom the family did not nominate. The links
 * are read in id order, so every pick is stable (C13 review N3); two guardians marked primary cannot both
 * be: People keeps one primary per student (`guardian_students_school_id_student_id_primary_unique`, pinned).
 *
 * By the app (Stage 2 part 3, P25) the phone is not needed: the same order, and the first of it is taken, phone or
 * not (the marked primary, else the first by slot). The inbox reaches every guardian; push and email only those
 * who have them.
 */
final class ReminderRecipient
{
    /**
     * Each of $studentIds' guardian to remind, in one read; those with none left out. With $needsPhone (the SMS, and
     * the defaulters report) only a guardian with a phone; without it (the app), the first of the order.
     *
     * @param  list<string>  $studentIds
     * @return array<string, Guardian> student id => guardian (with a phone, when $needsPhone)
     */
    public static function forStudents(array $studentIds, bool $needsPhone = true): array
    {
        $links = GuardianStudent::query()->current()->whereIn('student_id', $studentIds)->with('guardian')->orderBy('id')->get()->groupBy('student_id');

        $chosen = [];
        foreach ($links as $studentId => $theirs) {
            $primary = $theirs->first(fn (GuardianStudent $link): bool => $link->is_primary);
            // A stable sort of links read in id order: within a slot, the first by id.
            $candidates = $primary !== null ? [$primary] : $theirs->sortBy(fn (GuardianStudent $link): int => self::slot($link->role))->all();
            foreach ($candidates as $link) {
                if ($link->guardian !== null && (! $needsPhone || $link->guardian->phone !== null)) {
                    // The cast is for the type alone: a student id key is a UUID, never read as an int.
                    $chosen[(string) $studentId] = $link->guardian; // @pest-mutate-ignore: RemoveStringCast

                    break;
                }
            }
        }

        return $chosen;
    }

    /**
     * The slot's place in the order: Father, Mother, Guardian, then none. Only the order matters: the first place
     * moved below 0, or the last above 3, orders the same, so those two mutants are ignored.
     */
    private static function slot(?GuardianRole $role): int
    {
        return match ($role) {
            GuardianRole::Father => 0, // @pest-mutate-ignore: DecrementInteger
            GuardianRole::Mother => 1,
            GuardianRole::Guardian => 2,
            null => 3, // @pest-mutate-ignore: IncrementInteger
        };
    }
}
