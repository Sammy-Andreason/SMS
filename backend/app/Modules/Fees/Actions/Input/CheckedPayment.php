<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Input;

use App\Modules\Fees\Calculation\BankRefKey;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * A payment form's submission (RecordPaymentInput) checked from the input alone, as RecordPayment records and hashes
 * it: the id a UUID; not an opening credit (C15's); a deposit account given; the reference and its key for every
 * method but cash (D18, judged on the key; one typed for cash is not kept); payer and note trimmed; at least one line,
 * each above nothing, for a student id given once. The lines are in student id order, each with its place on the
 * form (`lines.N`), so a refusal names the line the clerk typed.
 */
final readonly class CheckedPayment
{
    /**
     * @param  array<string, int>  $positions  each student's line's place on the form, by student id
     * @param  list<PaymentLineInput>  $lines  in student id order
     */
    private function __construct(
        public string $id,
        public CarbonImmutable $receivedOn,
        public PaymentMethod $method,
        public string $depositAccountId,
        public ?string $bankRef,
        public ?string $bankRefKey,
        public ?string $payerName,
        public ?string $note,
        public array $lines,
        public array $positions,
        public bool $postOnToday,
        public bool $sameTransfer,
    ) {}

    public static function of(RecordPaymentInput $in): self
    {
        if (! Str::isUuid($in->id)) {
            throw new FieldError('form', 'fees.payment.id_invalid');
        }
        if (! $in->method->isReceived()) {
            throw new FieldError('method', 'fees.payment.method_invalid');
        }
        $depositAccountId = $in->depositAccountId ?? throw new FieldError('deposit_account_id', 'fees.payment.deposit_account_required');

        $reference = null;
        $key = null;
        if ($in->method->needsReference()) {
            $reference = FieldInput::text($in->bankRef, new FieldError('bank_ref', 'fees.payment.reference_invalid'));
            $key = BankRefKey::normalise((string) $reference);
            if ($key === '') {
                throw new FieldError('bank_ref', 'fees.payment.reference_required');
            }
        }

        if ($in->lines === []) {
            throw new FieldError('lines', 'fees.payment.no_lines');
        }
        $lines = [];
        $positions = [];
        foreach ($in->lines as $index => $line) {
            if (! $line->amount->isPositive()) {
                throw new FieldError("lines.{$index}.amount", 'fees.payment.line_amount_required');
            }
            if (! Str::isUuid($line->studentId)) {
                throw new FieldError("lines.{$index}.student_id", 'fees.payment.student_unknown');
            }
            if (isset($lines[$line->studentId])) {
                throw new FieldError("lines.{$index}.student_id", 'fees.payment.student_twice');
            }
            $lines[$line->studentId] = $line;
            $positions[$line->studentId] = $index;
        }
        ksort($lines);

        return new self(
            $in->id,
            CalendarDay::of($in->receivedOn),
            $in->method,
            $depositAccountId,
            $reference,
            $key,
            FieldInput::text($in->payerName, new FieldError('payer_name', 'fees.payment.payer_name_invalid')),
            FieldInput::text($in->note, new FieldError('note', 'fees.payment.note_invalid'), FieldInput::MAX_LONG_TEXT),
            array_values($lines),
            $positions,
            $in->postOnToday,
            $in->sameTransfer,
        );
    }

    /** @return list<string> the students, in id order */
    public function studentIds(): array
    {
        return array_map(fn (PaymentLineInput $line): string => $line->studentId, $this->lines);
    }

    /** The payment's amount: the sum of its lines. */
    public function amount(): Money
    {
        return Money::sum(array_map(fn (PaymentLineInput $line): Money => $line->amount, $this->lines));
    }

    /** `lines.N.<field>` for $studentId's line, as the form placed it. */
    public function field(string $studentId, string $field): string
    {
        return "lines.{$this->positions[$studentId]}.{$field}";
    }

    /**
     * What was submitted under the id (design 5.3), as stored in `payload_hash`: everything but the id. "The same
     * transfer" only when ticked (pilot plan B2.2a), so a form in flight before it existed replays as before.
     */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            'received_on' => $this->receivedOn->toDateString(),
            'method' => $this->method->value,
            'deposit_account_id' => $this->depositAccountId,
            'bank_ref' => $this->bankRef,
            'bank_ref_key' => $this->bankRefKey,
            'payer_name' => $this->payerName,
            'note' => $this->note,
            'lines' => array_map(fn (PaymentLineInput $line): array => [
                'student_id' => $line->studentId,
                'amount' => $line->amount->chhetrum,
                'split' => self::split($line),
            ], $this->lines),
            'post_on_today' => $this->postOnToday,
            ...($this->sameTransfer ? ['same_transfer' => true] : []),
        ]));
    }

    /** @return list<array{string, int}>|null the line's split in charge order */
    private static function split(PaymentLineInput $line): ?array
    {
        if ($line->manualSplit === null) {
            return null;
        }
        $split = array_map(fn (array $part): array => [$part['chargeId'], $part['amount']->chhetrum], $line->manualSplit);
        sort($split);

        return $split;
    }
}
