<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\MarkRefundPaid;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Support\ReceiptNumbers;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Platform\Authorization\Role;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Money\FeeDocumentChecks;

/*
 * The money harness's checks of design 10.2 properties 5 and 6 read from the fee rows (FeeDocumentChecks): each finds
 * what it is for in books broken on purpose, and nothing in books the Actions wrote.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('finds a fee journal without its document, and a document with a journal it has no reason for', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the books are broken on purpose');
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 20_000]]);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(VoidPayment::class)->handle($payment, 'The transfer was reversed');

    // The Actions' books: the charge issued, the payment recorded and voided, nothing else.
    expect(FeeDocumentChecks::journalProblems())->toBe([]);

    // A charge's journal with no charge behind it.
    $stray = (string) Str::uuid7();
    $poster = app(Poster::class);
    $charge = FeeCharge::query()->where('enrolment_id', $pema->id)->sole();
    Transactions::run(function () use ($poster, $stray, $pema, $charge): void {
        $poster->post(ChargeIssued::request($stray, $pema->student_id, FeePayments::account('4010'), Money::ngultrum(100), CarbonImmutable::parse('2026-03-20'), 'Not a charge'));
        // The real charge's journal reversed as though voided: a charge is never voided.
        $poster->reverse(app(SourceJournals::class)->journal(ChargeIssued::SOURCE_TYPE, $charge->id, ChargeIssued::EVENT) ?? throw new LogicException('No P1.'), null, 'Entered twice', 'voided');
    });

    expect(FeeDocumentChecks::journalProblems())->toBe([
        "A journal of fees.charge {$stray} has no document.",
        "fees.charge {$charge->id} has the journals {\"issued\":1,\"voided\":1}, not {\"issued\":1}.",
    ]);
});

it('reads each opening credit number in the year it was handed out in (review N4)', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the numbers are broken on purpose');
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['pema' => $pema] = FeePayments::school();
    app(RecordOpeningCredit::class)->handle($pema->student_id, Money::ngultrum(1_000));

    expect(FeeDocumentChecks::numberProblems())->toBe([]);

    // As many numbers handed out as credits, but one in a year with no credit: summed across the years, it would pass.
    Transactions::run(fn (): int => app(Numbering::class)->next(RecordOpeningCredit::COUNTER, '2027'));
    Transactions::run(fn (): int => app(Numbering::class)->next(RecordOpeningCredit::COUNTER, '2027'));

    expect(FeeDocumentChecks::numberProblems())->toBe([
        'The opening document numbers of 2027 read [], not 1 to 2.',
    ]);
});

it('finds a receipt number, an opening credit number or a refund voucher number handed out with no document', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the numbers are broken on purpose');
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 14_000]]);

    expect(FeeDocumentChecks::numberProblems())->toBe([]);

    // A number taken and its payment lost (a counter moved round RecordPayment).
    Transactions::run(function (): void {
        app(Numbering::class)->next(ReceiptNumbers::COUNTER, '2026');
        app(Numbering::class)->next(RecordOpeningCredit::COUNTER, '2026');
        app(Numbering::class)->next(MarkRefundPaid::COUNTER, '2026');
    });

    expect(FeeDocumentChecks::numberProblems())->toBe([
        'The receipts of 2026 are not whole: {"issued":2,"listed":1,"missing":1,"duplicated":0,"unread":0}.',
        'The opening document numbers of 2026 read [], not 1 to 1.',
        'The refund voucher numbers of 2026 read [], not 1 to 1.',
    ]);
});
