<?php

declare(strict_types=1);

use App\Modules\Fees\Http\PrintDepositReceipt;
use App\Modules\Fees\Http\PrintReceipt;
use App\Modules\Fees\Livewire\Approvals;
use App\Modules\Fees\Livewire\Calendar;
use App\Modules\Fees\Livewire\Claims;
use App\Modules\Fees\Livewire\Concessions;
use App\Modules\Fees\Livewire\ConcessionTypes;
use App\Modules\Fees\Livewire\FeeHeads;
use App\Modules\Fees\Livewire\FeeSetup;
use App\Modules\Fees\Livewire\FeeStatus;
use App\Modules\Fees\Livewire\NeedsAttention;
use App\Modules\Fees\Livewire\OpeningBalances;
use App\Modules\Fees\Livewire\Payments;
use App\Modules\Fees\Livewire\Refunds;
use App\Modules\Fees\Livewire\Reminders;
use App\Modules\Fees\Livewire\RemindersLog;
use App\Modules\Fees\Livewire\Reports;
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

    // Each student's opening balance, typed or imported from Excel (design 7.1, 3.16; C15); locked once the
    // switch-over month is closed.
    Route::livewire('/opening', OpeningBalances::class)->name('opening');
});

// A section's students with their plan, billing period and own heads (?section=, ?year=): Fee setup by class.
Route::prefix('fees')->name('fees.')->middleware(['can:fees.enrolment.manage', 'module:fees'])->group(function (): void {
    Route::livewire('/setup', FeeSetup::class)->name('setup');
});

// One student's fees (People's student page links it, manifest studentLinks).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.status.view', 'module:fees'])->group(function (): void {
    Route::livewire('/students/{student}', StudentFees::class)->name('students.show');

    // Payments (design 7.1): the list, one payment's receipt, and what prints it (the stored PDF, or the print view
    // from the rows while none is stored).
    Route::livewire('/payments', Payments\Index::class)->name('payments');
    Route::livewire('/payments/{payment}/receipt', Payments\Receipt::class)->name('payments.receipt');
    Route::get('/payments/{payment}/receipt/print', PrintReceipt::class)->name('payments.print');
    // A security deposit's receipt to print (pilot plan B2.6), from the student's deposit history.
    Route::get('/deposits/{deposit}/receipt/print', PrintDepositReceipt::class)->name('deposits.print');

    // Fee status (design 7.1, C12): school, class, section and student, read only, with Export. Not a facilitator's (D33).
    Route::livewire('/status', FeeStatus::class)->name('status');
});

// The payment form (design 7.4): the accountant's (fees.payment.record), never support's or a facilitator's.
Route::prefix('fees')->name('fees.')->middleware(['can:fees.payment.record', 'module:fees'])->group(function (): void {
    Route::livewire('/payments/record', Payments\Record::class)->name('payments.record');
});

// Concessions (design 7.1, D11): the list with status, the propose form and the end form (fees.concession.manage).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.concession.manage', 'module:fees'])->group(function (): void {
    Route::livewire('/concessions', Concessions\Index::class)->name('concessions');
    Route::livewire('/concessions/create', Concessions\Form::class)->name('concessions.create');
    Route::livewire('/concessions/{concession}/end', Concessions\End::class)->name('concessions.end');
});

// The Fees approvals screens (plan N5): what waits for this user's decision, a tab per kind of document. Every fee
// approve permission is the principal's (D33), and a guard rail holds that the roles granted one are granted them all
// (FeesPermission::APPROVE), so each tab's route names its own kind's (cancellations stand for write-offs); each tab lists its documents by their own
// permission (Queries\FeeApprovals).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.concession.approve', 'module:fees'])->group(function (): void {
    Route::livewire('/approvals', Approvals\Index::class)->name('approvals');
});
Route::prefix('fees')->name('fees.')->middleware(['can:fees.cancellation.approve', 'module:fees'])->group(function (): void {
    Route::livewire('/approvals/adjustments', Approvals\Adjustments::class)->name('approvals.adjustments');
});
Route::prefix('fees')->name('fees.')->middleware(['can:fees.refund.approve', 'module:fees'])->group(function (): void {
    Route::livewire('/approvals/refunds', Approvals\Refunds::class)->name('approvals.refunds');
});
// The releases of security deposits waiting (pilot plan B2.4b): the principal's (fees.deposit.approve).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.deposit.approve', 'module:fees'])->group(function (): void {
    Route::livewire('/approvals/deposits', Approvals\DepositReleases::class)->name('approvals.deposits');
    // Every release with its status (pilot plan B2.6): the accountant's list on the principal's own route, so the
    // principal voids a release paid on an earlier day (VoidDepositRelease, D20); the same screen as
    // fees.refunds.deposits (ScreenPermissions::MULTI_ROUTE_SCREENS).
    Route::livewire('/approvals/deposits/all', Refunds\DepositReleases::class)->name('approvals.deposits.all');
});

// Refunds and write-offs (design 7.1, C10b): the refunds asked for, with their status, "Mark paid" for an approved one
// and Void; and the write-off requests with theirs. The accountant's (fees.refund.request).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.refund.request', 'module:fees'])->group(function (): void {
    Route::livewire('/refunds', Refunds\Index::class)->name('refunds');
    Route::livewire('/refunds/write-offs', Refunds\WriteOffs::class)->name('refunds.write-offs');
});
// The releases of security deposits with their status (pilot plan B2.6): Mark paid on an approved one with a refund
// part, and Void where VoidDepositRelease allows it. The accountant's (fees.deposit.record); the principal opens the
// same screen on fees.approvals.deposits.all.
Route::prefix('fees')->name('fees.')->middleware(['can:fees.deposit.record', 'module:fees'])->group(function (): void {
    Route::livewire('/refunds/deposits', Refunds\DepositReleases::class)->name('refunds.deposits');
});

// The Needs attention worklist (design 7.1, 4.3; C11): leavers to settle, re-admitted students' months to re-issue,
// class corrections, enrolments on the default plan, advance to apply and reminders the SMS cap stopped (C13), each
// with its action (fees.charge.adjust).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.charge.adjust', 'module:fees'])->group(function (): void {
    Route::livewire('/attention', NeedsAttention\Leavers::class)->name('attention');
    Route::livewire('/attention/away', NeedsAttention\Away::class)->name('attention.away');
    Route::livewire('/attention/readmitted', NeedsAttention\Readmitted::class)->name('attention.readmitted');
    Route::livewire('/attention/class', NeedsAttention\ClassCorrections::class)->name('attention.class');
    Route::livewire('/attention/plan', NeedsAttention\DefaultPlans::class)->name('attention.plan');
    Route::livewire('/attention/advance', NeedsAttention\Advance::class)->name('attention.advance');
    Route::livewire('/attention/cap', NeedsAttention\CapStopped::class)->name('attention.cap');
});

// Overdue SMS reminders (design 7.1, 9.2; C13): the settings with today's preview and this month's SMS against the
// cap, for whoever holds the settings' permissions (fees.reminder.manage or settings.money.manage: one route
// permission, fees.reminder.schedule, granted to exactly those roles; E1 review I2); and the log, the accountant's.
Route::prefix('fees')->name('fees.')->middleware(['can:fees.reminder.schedule', 'module:fees'])->group(function (): void {
    Route::livewire('/reminders', Reminders::class)->name('reminders');
});
Route::prefix('fees')->name('fees.')->middleware(['can:fees.reminder.manage', 'module:fees'])->group(function (): void {
    Route::livewire('/reminders/log', RemindersLog::class)->name('reminders.log');
});

// The fee reports (design 7.3, 8.1; C14): the list and each report (?report=) with Export. Read only; the accountant's,
// the principal's, the school admin's and support's (fees.report.view), never a facilitator's (D33).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.report.view', 'module:fees'])->group(function (): void {
    Route::livewire('/reports', Reports::class)->name('reports');
});

// The payment proof queue (Stage 2 part 3, F6): parents' mBoB and MPay payment proof, confirmed (with
// fees.payment.record, checked by the screen and RecordPayment) or rejected by accounts (fees.claim.verify).
Route::prefix('fees')->name('fees.')->middleware(['can:fees.claim.verify', 'module:fees'])->group(function (): void {
    Route::livewire('/claims', Claims\Index::class)->name('claims');
});
