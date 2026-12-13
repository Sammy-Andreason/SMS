<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Actions;

use App\Modules\Discipline\DisciplinePermission;
use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\People\Models\Student;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Withdraws a discipline note: its author, or a holder of `discipline.note.view_all` (the principal); anyone else is
 * 403 discipline.not_yours. A reason is required (trimmed, up to 255 characters). Once: a second withdrawal is 409
 * discipline.withdrawn (found under the row lock). The note stays, shown as withdrawn; the change is audited as
 * `discipline.note.withdrawn` with the reason (one event, not also `.updated`), and the family is told
 * (`discipline.note_withdrawn`).
 */
final readonly class WithdrawNote
{
    public const string AUDIT = 'discipline.note.withdrawn';

    public function __construct(
        private CurrentSchool $current,
        private AuditWriter $audit,
        private Notifier $notifier,
        private Audiences $audiences,
    ) {}

    public function handle(DisciplineNote $note, ?string $reason): void
    {
        $this->current->require();
        $access = AccessContext::requireAny(DisciplinePermission::NOTE_CREATE, DisciplinePermission::NOTE_VIEW_ALL);
        $staffId = $access->staffId ?? throw new AuthorizationException;

        if ($note->author_staff_id !== $staffId && ! $access->can(DisciplinePermission::NOTE_VIEW_ALL)) {
            throw new Problem(403, ProblemCodes::DISCIPLINE_NOT_YOURS);
        }

        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'discipline.note.withdraw_reason_required'));

        Transactions::run(function () use ($note, $reason, $staffId): void {
            $locked = DisciplineNote::query()->lockForUpdate()->findOrFail($note->id);

            if ($locked->isWithdrawn()) {
                throw new Problem(409, ProblemCodes::DISCIPLINE_WITHDRAWN);
            }

            $after = ['withdrawn_at' => now(), 'withdrawn_by_staff_id' => $staffId, 'withdraw_reason' => $reason];
            // Saved quietly so the model's own `.updated` event is not written as well: this is the withdrawal's.
            $locked->forceFill($after)->saveQuietly();
            $this->audit->record(self::AUDIT, $locked, before: ['withdrawn_at' => null, 'withdrawn_by_staff_id' => null, 'withdraw_reason' => null], after: [
                'withdrawn_at' => $locked->withdrawn_at?->toIso8601String(), 'withdrawn_by_staff_id' => $staffId, 'withdraw_reason' => $reason,
            ], reason: $reason);
            $note->setRawAttributes($locked->getAttributes(), true);

            $this->announce($locked);
        });
    }

    private function announce(DisciplineNote $note): void
    {
        $student = Student::query()->findOrFail($note->student_id);
        $replace = ['name' => $student->first_name, 'category' => $note->category->label(), 'date' => $note->day->translatedFormat('j M Y')];

        foreach ($this->audiences->familyOf($student->id) as $to) {
            $self = $to->kind === SubjectKind::Student->value;
            $this->notifier->notify('discipline.note_withdrawn', $to, new AppNotice(
                (string) __($self ? 'discipline.notice.note_withdrawn.self.title' : 'discipline.notice.note_withdrawn.title', $replace),
                (string) __($self ? 'discipline.notice.note_withdrawn.self.body' : 'discipline.notice.note_withdrawn.body', $replace),
                DisciplineNote::TARGET_KIND,
                $note->id,
                $note->student_id,
                (string) __('discipline.notice.note_withdrawn.subject'),
            ));
        }
    }
}
