<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\RecordsOpeningBalance;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\OpeningCredit;
use App\Modules\Fees\Support\OpeningBalancesLock;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\ConstraintMode;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Str;

/**
 * A student's opening credit (design 3.16, D46; C15): what the old books held for them on the switch-over date, as one
 * payment of method `opening`, into no money account and with no reference, received and entered on the switch-over
 * date, its one line the student's, all of it held in advance (nothing is allocated: generation or Needs attention
 * applies it, D16); numbered by its own counter (`opening`, `fees.opening.format`, OPN-…), so the receipt register
 * holds real receipts only and the collection reports leave it out; posted P7 (Opening balance equity against the
 * student's advance, an opening journal); `fees.opening.credit` written. fees.setup.manage.
 *
 * Refused as opening arrears are (Concerns\RecordsOpeningBalance), an enrolment needed too (the locks and the
 * triggers need its fee enrolment). With $notBilled, a leaver's fee enrolment is marked not billed, as for arrears.
 *
 * Lock order (design 5.5, Counter order): the student FOR KEY SHARE, the enrolment FOR SHARE, the fee enrolments FOR
 * UPDATE, the switch-over month FOR SHARE (Periods::lockOpen, which names the financial year), then the opening
 * number, then the journal's.
 */
final readonly class RecordOpeningCredit
{
    use RecordsOpeningBalance;

    public const string AUDIT = 'fees.opening.credit';

    /** The counter opening credits are numbered by, per financial year, and the setting of its pattern. */
    public const string COUNTER = 'opening';

    public const string FORMAT = 'fees.opening.format';

    public function __construct(
        private CurrentSchool $current,
        private OpeningBalancesLock $lock,
        private Periods $periods,
        private EnsureFeeEnrolment $ensure,
        private Numbering $numbering,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    public function handle(string $studentId, Money $amount, ?string $enrolmentId = null, bool $notBilled = false): FeePayment
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::SETUP)->userId;

        return Transactions::run(fn (): FeePayment => $this->write($studentId, $amount, $enrolmentId, $notBilled, $userId));
    }

    /** The credit written under the caller's transaction, as $userId (the import's commit; $locked as for arrears). */
    public function write(string $studentId, Money $amount, ?string $enrolmentId, bool $notBilled, string $userId, ?Enrolment $locked = null): FeePayment
    {
        Transactions::requireTransaction('RecordOpeningCredit::write()');
        self::checkAmount($amount);
        $switchOver = $this->lock->open();
        $this->lockStudent($studentId, $enrolmentId, $notBilled, $userId, $locked);
        $number = $this->numbering->formatted(self::COUNTER, self::FORMAT, $this->periods->lockOpen($switchOver))->number;

        $payment = FeePayment::query()->create([
            'receipt_no' => $number,
            'received_on' => $switchOver->toDateString(),
            'entry_date' => $switchOver->toDateString(),
            'method' => PaymentMethod::Opening,
            'amount' => $amount,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            // Every payment carries one; nothing reads an opening credit's (one entry a student is the look under the locks).
            'payload_hash' => hash('sha256', (string) Str::uuid7()),
        ]);
        FeePaymentLine::query()->create(['fee_payment_id' => $payment->id, 'student_id' => $studentId, 'amount' => $amount]);
        ConstraintMode::check('fee_payment_lines_sum');

        $this->poster->post(OpeningCredit::request($payment->id, $studentId, $amount, $switchOver, (string) __('fees.opening.credit_journal', ['number' => $number])));
        $this->audit->record(self::AUDIT, $payment, after: ['number' => $number, 'amount' => $amount->chhetrum, 'received_on' => $switchOver->toDateString(), 'not_billed' => $notBilled, 'by' => $userId]);

        return $payment;
    }
}
