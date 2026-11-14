<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\Subject;

/**
 * Brings an archived subject of the current school back (owner decision O17). SaveSubject's `archived` flag does
 * the work, as it does for ArchiveSubject: the date is cleared and Auditable writes `school.subject.restored`. The
 * subject is offered in the class subjects picker again.
 */
final readonly class RestoreSubject
{
    public function __construct(private SaveSubject $save) {}

    public function handle(Subject $subject): Subject
    {
        return $this->save->handle(['archived' => false], $subject);
    }
}
