<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Actions;

use App\Modules\Discipline\DisciplinePermission;
use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\Discipline\Queries\NoteVisibility;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Tenancy\CurrentSchool;

/**
 * A parent ticks "I have read this" on a note about their current child (`discipline.note.view_child`), with at most
 * one reply of up to 1,000 characters, trimmed (blank is none). Once per note, whichever guardian does it
 * (409 discipline.already_acknowledged, found under the row lock); never on a withdrawn note (409
 * discipline.withdrawn). A note that is not about one of the caller's current children is 404, as if it did not
 * exist. The author is told (`discipline.note_acknowledged`) when still on the staff.
 */
final readonly class AcknowledgeNote
{
    public const int MAX_REPLY = 1000;

    public function __construct(private CurrentSchool $current, private Notifier $notifier, private Audiences $audiences) {}

    public function handle(DisciplineNote $note, ?string $reply): void
    {
        $this->current->require();
        $access = AccessContext::require(DisciplinePermission::NOTE_VIEW_CHILD);
        $guardianId = NoteVisibility::guardianOf($note->student_id, $access->guardianIds)
            ?? throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        $reply = FieldInput::text($reply, new FieldError('reply', 'discipline.note.reply_too_long'), self::MAX_REPLY);

        Transactions::run(function () use ($note, $reply, $guardianId): void {
            $locked = DisciplineNote::query()->lockForUpdate()->findOrFail($note->id);

            if ($locked->isWithdrawn()) {
                throw new Problem(409, ProblemCodes::DISCIPLINE_WITHDRAWN);
            }

            if ($locked->acknowledged_at !== null) {
                throw new Problem(409, ProblemCodes::DISCIPLINE_ALREADY_ACKNOWLEDGED);
            }

            $locked->forceFill(['acknowledged_at' => now(), 'acknowledged_by_guardian_id' => $guardianId, 'parent_reply' => $reply])->save();
            $note->setRawAttributes($locked->getAttributes(), true);

            $this->announce($locked);
        });
    }

    private function announce(DisciplineNote $note): void
    {
        $author = $this->audiences->staff($note->author_staff_id);
        if ($author === null) {
            return;
        }

        $guardian = Guardian::query()->findOrFail($note->acknowledged_by_guardian_id);
        $student = Student::query()->findOrFail($note->student_id);
        $replace = ['name' => $student->fullName(), 'category' => $note->category->label(), 'reply' => $note->parent_reply ?? ''];

        $this->notifier->notify('discipline.note_acknowledged', $author, new AppNotice(
            (string) __('discipline.notice.note_acknowledged.title', ['by' => $guardian->name]),
            (string) __($note->parent_reply === null ? 'discipline.notice.note_acknowledged.body' : 'discipline.notice.note_acknowledged.reply_body', $replace),
            DisciplineNote::TARGET_KIND,
            $note->id,
            $note->student_id,
        ));
    }
}
