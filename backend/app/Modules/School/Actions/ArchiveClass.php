<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\SchoolClass;

/**
 * Archives a class of the current school (never deletes it: its sections and history stay). SaveClass's `archived`
 * flag does the work, so the rules are one: the first date is kept, and Auditable writes `school.class.archived`.
 * An archived class is left out of the section form's class picker.
 */
final readonly class ArchiveClass
{
    public function __construct(private SaveClass $save) {}

    public function handle(SchoolClass $class): SchoolClass
    {
        return $this->save->handle(['archived' => true], $class);
    }
}
