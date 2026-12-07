<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Banking\Support\BankLineLinks;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Actions\SwitchModule;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;

/*
 * The Reconcile screen (design 3.10, 7.2; plan F3b, M3, M4): for a bank and a date range, the statement lines on the
 * left (matched, proposed, unmatched) and the books' uncleared lines on the right (and the voided entries, apart, for a
 * bounced cheque); the accountant confirms or turns down a proposal, matches lines by hand, runs the matcher, voids a
 * match with a reason, and creates a missing entry from a statement line: a bank charge or interest, or a transfer, in
 * Banking's own forms (matched after their Save), or Record payment and Pay bills in their modules (bankLineLinks).
 * Whoever sees the books sees the screen; only banking.reconcile matches.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('offers record payment for money in and pay bills for money out, only to someone who may', function (): void {
    ['school' => $school, 'accountant' => $accountant] = FeePayments::school();
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();
    $bank = LedgerChart::account('1100')->id;
    $line = ['amount' => '4500.00', 'date' => '2026-11-13', 'reference' => 'FT 7001', 'account' => $bank];
    $query = '?amount=4500.00&date=2026-11-13&reference=FT%207001&account='.$bank;

    expect(app(BankLineLinks::class)->for('in', $line))->toBe([['url' => route('fees.payments.record', ['school' => $school]).$query, 'label' => __('fees.bank_line.record_payment')]])
        ->and(app(BankLineLinks::class)->for('out', $line))->toBe([['url' => route('payables.pay', ['school' => $school]).$query, 'label' => __('payables.bank_line.pay_bills')]]);

    // The principal and support may record neither.
    foreach ([Role::Principal, Role::Support] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(app(BankLineLinks::class)->for('in', $line))->toBe([])
            ->and(app(BankLineLinks::class)->for('out', $line))->toBe([]);
    }

    // Payables off: no Pay bills.
    ActsInSchool::signedIn($school, ActsInSchool::setupAdmin($school));
    app(SwitchModule::class)->handle('payables', false);
    ActsInSchool::signedIn($school, $accountant);
    expect(app(BankLineLinks::class)->for('out', $line))->toBe([]);
});
