<?php

declare(strict_types=1);

namespace App\Modules\School;

use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\ClassSubject;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\Models\Subject;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class SchoolServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'school.academic_year' => AcademicYear::class,
            'school.class' => SchoolClass::class,
            'school.section' => Section::class,
            'school.subject' => Subject::class,
            'school.class_subject' => ClassSubject::class,
        ]);
    }
}
