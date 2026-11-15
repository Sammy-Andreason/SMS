<?php

declare(strict_types=1);

use App\Modules\Fees\Livewire\Calendar;
use App\Modules\Fees\Livewire\ConcessionTypes;
use App\Modules\Fees\Livewire\FeeHeads;
use App\Modules\Fees\Livewire\FeeSetup;
use App\Modules\Fees\Livewire\Schedule;
use App\Modules\Fees\Livewire\StartFees;
use App\Modules\Fees\Livewire\StudentFees;
use Illuminate\Support\Facades\Route;

// Fees screens, inside the /s/{school:slug} group (auth, school.web). Fees setup is the accountant's
// (fees.setup.manage, design 7.1), the lists included; so is each student's fee setup (fees.enrolment.manage). A
// student's fees are for whoever may see fee status (fees.status.view).

// The start route (switch.startRoute): it is how fees get switched on, so it has no `module:fees`.
Route::livewire('/fees/start', StartFees::class)->middleware('can:fees.setup.manage')->name('fees.start');

Route::prefix('fees')->name('fees.')->middleware(['can:fees.setup.manage', 'module:fees'])->group(function (): void {
    Route::livewire('/heads', FeeHeads\Index::class)->name('heads');
    Route::livewire('/heads/create', FeeHeads\Form::class)->name('heads.create');
    Route::livewire('/heads/{head}/edit', FeeHeads\Form::class)->name('heads.edit');

    Route::livewire('/concession-types', ConcessionTypes\Index::class)->name('concession-types');
    Route::livewire('/concession-types/create', ConcessionTypes\Form::class)->name('concession-types.create');
    Route::livewire('/concession-types/{type}/edit', ConcessionTypes\Form::class)->name('concession-types.edit');

    // An academic year's fee schedule (?year=, ?version=): the draft to edit and publish, earlier versions read-only.
    Route::livewire('/schedule', Schedule::class)->name('schedule');

    // An academic year's fee calendar (?year=): its instalments' dates, and the default calendar to create.
    Route::livewire('/calendar', Calendar::class)->name('calendar');
});

// A section's students with their plan, billing period and own heads (?section=, ?year=): Fee setup by class.
Route::prefix('fees')->name('fees.')->middleware(['can:fees.enrolment.manage', 'module:fees'])->group(function (): void {
    Route::livewire('/setup', FeeSetup::class)->name('setup');
});

// One student's fees (People's student page links it, manifest studentLinks).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.status.view', 'module:fees'])->group(function (): void {
    Route::livewire('/students/{student}', StudentFees::class)->name('students.show');
});
