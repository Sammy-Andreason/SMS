<?php

declare(strict_types=1);

use App\Modules\School\Livewire\AcademicYears;
use App\Modules\School\Livewire\Calendar;
use App\Modules\School\Livewire\Classes;
use App\Modules\School\Livewire\Sections;
use App\Modules\School\Livewire\Subjects;
use Illuminate\Support\Facades\Route;

// School setup screens, inside the /s/{school:slug} group (auth, school.web). Lists need the view permission;
// forms need the permission their Action is written under.

Route::prefix('setup')->name('school.setup.')->group(function (): void {
    Route::livewire('/years', AcademicYears\Index::class)->middleware('can:school.structure.view')->name('years');
    Route::livewire('/years/create', AcademicYears\Form::class)->middleware('can:school.year.manage')->name('years.create');
    Route::livewire('/years/{year}/edit', AcademicYears\Form::class)->middleware('can:school.year.manage')->name('years.edit');

    Route::livewire('/classes', Classes\Index::class)->middleware('can:school.structure.view')->name('classes');
    Route::livewire('/classes/create', Classes\Form::class)->middleware('can:school.class.manage')->name('classes.create');
    Route::livewire('/classes/{class}/edit', Classes\Form::class)->middleware('can:school.class.manage')->name('classes.edit');
    Route::livewire('/classes/{class}/subjects', Subjects\ClassSubjects::class)->middleware('can:school.subject.manage')->name('class-subjects');

    Route::livewire('/sections', Sections\Index::class)->middleware('can:school.structure.view')->name('sections');
    Route::livewire('/sections/create', Sections\Form::class)->middleware('can:school.class.manage')->name('sections.create');
    Route::livewire('/sections/{section}/edit', Sections\Form::class)->middleware('can:school.class.manage')->name('sections.edit');

    Route::livewire('/subjects', Subjects\Index::class)->middleware('can:school.structure.view')->name('subjects');
    Route::livewire('/subjects/create', Subjects\Form::class)->middleware('can:school.subject.manage')->name('subjects.create');
    Route::livewire('/subjects/{subject}/edit', Subjects\Form::class)->middleware('can:school.subject.manage')->name('subjects.edit');

    // The calendar's weekdays and closures: set on the web by their managers only (the apps read the API).
    Route::livewire('/calendar', Calendar\Index::class)->middleware('can:school.calendar.manage')->name('calendar');
});
