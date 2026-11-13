<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\Subject;

/**
 * Archives a subject of the current school (never deletes it). SaveSubject's `archived` flag does the work: the
 * first date is kept, and Auditable writes `school.subject.archived`. An archived subject is left out of the class
 * subjects picker; classes already taught it keep it.
 */
final readonly class ArchiveSubject
{
    public function __construct(private SaveSubject $save) {}

    public function handle(Subject $subject): Subject
    {
        return $this->save->handle(['archived' => true], $subject);
    }
}
