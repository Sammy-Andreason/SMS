<?php

declare(strict_types=1);

use App\Modules\People\Livewire\GuardiansWithoutEmail;
use App\Modules\People\Livewire\ImportStudents;
use App\Modules\People\Livewire\Staff;
use App\Modules\People\Livewire\Students;
use Illuminate\Support\Facades\Route;

// Staff and student screens, inside the /s/{school:slug} group (auth, school.web).

Route::livewire('/staff', Staff\Index::class)->middleware('can:people.staff.view')->name('people.staff');
Route::livewire('/staff/create', Staff\Form::class)->middleware('can:people.staff.manage')->name('people.staff.create');
// After /staff/create, which it would otherwise take for a staff member.
Route::livewire('/staff/{staff}', Staff\Show::class)->middleware('can:people.staff.view')->name('people.staff.show');
Route::livewire('/staff/{staff}/edit', Staff\Form::class)->middleware('can:people.staff.manage')->name('people.staff.edit');
Route::livewire('/staff/{staff}/position', Staff\PositionForm::class)->middleware('can:people.staff.manage')->name('people.staff.position');
// Both: the account is a private detail (T5); the screen checks people.staff.private again on every request.
Route::livewire('/staff/{staff}/bank', Staff\BankAccountForm::class)->middleware(['can:people.staff.manage', 'can:people.staff.private'])->name('people.staff.bank');
// A staff member's documents are a private detail too (T5), added from the staff page, so also people.staff.view (ruling
// T94); the screen checks both again on every request. Private first: the screen's own permission (ScreenPermissions).
Route::livewire('/staff/{staff}/documents/new', Staff\DocumentForm::class)->middleware(['can:people.staff.private', 'can:people.staff.view'])->name('people.staff.document');

Route::livewire('/students', Students\Index::class)->middleware('can:people.student.view')->name('people.students');
Route::livewire('/students/create', Students\Create::class)->middleware('can:people.student.manage')->name('people.students.create');
// Before /students/{student}, which would otherwise take "import" for a student.
Route::livewire('/students/import', ImportStudents::class)->middleware('can:people.student.import')->name('people.students.import');
Route::livewire('/students/{student}', Students\Show::class)->middleware('can:people.student.view')->name('people.students.show');
Route::livewire('/students/{student}/edit', Students\Edit::class)->middleware('can:people.student.manage')->name('people.students.edit');
Route::livewire('/students/{student}/change-section', Students\ChangeSection::class)->middleware('can:people.student.manage')->name('people.students.change-section');
Route::livewire('/students/{student}/leave', Students\MarkLeft::class)->middleware('can:people.student.manage')->name('people.students.leave');
Route::livewire('/students/{student}/enrol', Students\Enrol::class)->middleware('can:people.student.manage')->name('people.students.enrol');
// Re-admission is the school admin's alone (O14).
Route::livewire('/students/{student}/readmit', Students\Readmit::class)->middleware('can:people.student.readmit')->name('people.students.readmit');

// The office's list of parents still to be given an email (every parent has one: the app signs in with it).
Route::livewire('/people/guardians/no-email', GuardiansWithoutEmail::class)->middleware('can:people.student.manage')->name('people.guardians.no_email');

Route::livewire('/promotion', Students\Promote::class)->middleware('can:people.enrolment.promote')->name('people.promotion');
