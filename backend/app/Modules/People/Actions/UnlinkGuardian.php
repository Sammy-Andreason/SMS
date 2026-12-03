<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Takes a parent off a student (Task 22; permission people.student.manage, the signed-in user's own access), in one
 * transaction: the link is ended, never deleted. It keeps its row with when it ended, who ended it and $reason
 * (required, trimmed, at most 255 characters), and its audit event carries the reason. The guardian, shared by
 * siblings (O8), is not touched, and stays linked to their other children.
 *
 * An ended link frees its slot and its place as primary: if it was the primary one, the student has no primary
 * guardian until one is chosen. The last parent may be ended too (the add form allows a student with none); the
 * screen warns first. From the next request, a guardian left with no current link at the school holds no parent
 * role there (People's ParentRoleSource, asked by SchoolAccess on every request); nothing waits for a new sign-in.
 *
 * Refused with a FieldError: reason, blank or too long; link, not a link of this school (link_not_found), or already
 * ended (link_ended, found under the lock, so two unlinks at once end it once).
 *
 * The student's row is locked first (Student::lockForRelatedWrite, as LinkGuardian locks it), then the link: an
 * unlink and a link on the same student take turns.
 */
final readonly class UnlinkGuardian
{
    public const string PERMISSION = 'people.student.manage';

    public function __construct(private CurrentSchool $current) {}

    public function handle(GuardianStudent $link, string $reason): GuardianStudent
    {
        $this->current->require();
        $userId = AccessContext::require(self::PERMISSION)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'people.guardian.end_reason_required'));

        return Transactions::run(function () use ($link, $reason, $userId): GuardianStudent {
            Student::lockForRelatedWrite($link->student_id);
            $locked = GuardianStudent::query()->whereKey($link->id)->lockForUpdate()->first()
                ?? throw new FieldError('link', 'people.guardian.link_not_found');

            if ($locked->ended_at !== null) {
                throw new FieldError('link', 'people.guardian.link_ended');
            }

            $locked->forceFill(['ended_at' => now(), 'ended_by_user_id' => $userId, 'end_reason' => $reason])
                ->withAuditReason($reason)
                ->save();

            // The caller's copy shows what is stored.
            $link->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
