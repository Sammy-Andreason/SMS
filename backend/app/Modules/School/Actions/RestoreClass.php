<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\SchoolClass;

/**
 * Brings an archived class of the current school back (owner decision O17). SaveClass's `archived` flag does the
 * work, as it does for ArchiveClass: the date is cleared and Auditable writes `school.class.restored`. The class
 * is offered in the section form's class picker again.
 */
final readonly class RestoreClass
{
    public function __construct(private SaveClass $save) {}

    public function handle(SchoolClass $class): SchoolClass
    {
        return $this->save->handle(['archived' => false], $class);
    }
}
