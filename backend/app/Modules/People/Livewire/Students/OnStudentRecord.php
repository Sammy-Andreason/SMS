<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Models\Student;
use App\Platform\Tenancy\CurrentSchool;
use Livewire\Attributes\Locked;

/**
 * For a page that acts on one student from their record (Mark as left, Enrol in a year, Re-admit): the student's id as
 * locked state, this request's student row, the way back to the record's class tab, and the finish of a save there.
 * It checks no permission: each page checks its own, on mount and on every action.
 */
trait OnStudentRecord
{
    #[Locked]
    public string $recordId = '';

    /** This request's student row (not state: private). */
    private ?Student $student = null;

    protected function forStudent(Student $student): void
    {
        $this->recordId = $student->id;
        $this->student = $student;
    }

    protected function student(): Student
    {
        return $this->student ??= Student::query()->whereKey($this->recordId)->firstOrFail();
    }

    /** The student's record, on its class tab. */
    protected function studentUrl(): string
    {
        return route('people.students.show', ['school' => app(CurrentSchool::class)->require(), 'student' => $this->student(), 'tab' => 'office']);
    }

    /** After a save: back to the student's record (its class tab), showing $status there. */
    protected function finishOnStudent(string $status): void
    {
        $this->finishSave($status, 'people.students.show', ['student' => $this->student(), 'tab' => 'office']);
    }
}
