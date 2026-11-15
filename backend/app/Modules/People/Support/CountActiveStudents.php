<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Notifications\Contracts\ActiveStudentCount;

/** People's answer to the Platform's ActiveStudentCount: the current school's students with status `active`. */
final class CountActiveStudents implements ActiveStudentCount
{
    public function current(): int
    {
        return Student::query()->where('status', StudentStatus::Active)->count();
    }
}
