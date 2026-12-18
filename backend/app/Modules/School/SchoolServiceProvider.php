<?php

declare(strict_types=1);

namespace App\Modules\School;

use App\Modules\School\Actions\ClosedYearSections;
use App\Modules\School\Actions\CopySectionsForward;
use App\Modules\School\Calendar\SchoolDayCalendar;
use App\Modules\School\Calendar\StaffWorkingCalendar;
use App\Modules\School\Contracts\ClosedYearGate;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Contracts\SectionsForward;
use App\Modules\School\Contracts\StaffCalendar;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\ClassSubject;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\SchoolClosure;
use App\Modules\School\Models\Section;
use App\Modules\School\Models\Subject;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class SchoolServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // People's promotion page copies sections forward through this contract.
        $this->app->bind(SectionsForward::class, CopySectionsForward::class);
        // People's section change asks O18 (a closed year's sections) through this contract.
        $this->app->bind(ClosedYearGate::class, ClosedYearSections::class);
        // Every module's school days (Attendance, Leave). A bind, not a singleton: each resolve reads the current
        // school's weekdays, closures and years afresh.
        $this->app->bind(SchoolCalendar::class, SchoolDayCalendar::class);
        // Leave's staff working days (design 2026-12-18). A bind for the same reason.
        $this->app->bind(StaffCalendar::class, StaffWorkingCalendar::class);
    }

    public function boot(): void
    {
        // The setup screens' views (`school::livewire.*`) and components (`<x-school::setup.tabs>`).
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'school');
        // Livewire names this module's screens `school::...`, so a folder's `Index` component maps back to its class
        // (the name Livewire derives from the class alone drops `.index` and then cannot find it again).
        Livewire::addNamespace('school', classNamespace: 'App\\Modules\\School\\Livewire');
        Blade::anonymousComponentPath(__DIR__.'/Resources/views/components', 'school');

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'school.academic_year' => AcademicYear::class,
            'school.class' => SchoolClass::class,
            'school.section' => Section::class,
            'school.subject' => Subject::class,
            'school.class_subject' => ClassSubject::class,
            'school.closure' => SchoolClosure::class,
        ]);
    }
}
