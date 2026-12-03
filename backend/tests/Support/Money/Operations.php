<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\ApproveConcession;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\ProposeConcession;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Fixtures\Modules\FixturePosting\Actions\PostFixtureDocument;
use Tests\Fixtures\Modules\FixturePosting\Actions\ReverseFixtureDocument;
use Tests\Fixtures\Modules\FixturePosting\FixtureDocument;

/**
 * The registry of the money property generator (design 10.2, ARCHITECTURE 1.5 step 6): every operation the harness
 * picks from. Every Action that calls the Poster adds its operation here in the task that adds the Action
 * (PosterOperationsTest). The fixture module's post and reverse stay alongside the fee operations until C16, with
 * the ledger's own close and reopen and "replay the previous operation". C5b adds dues generation on a moving date,
 * C6 a concession proposed and approved, C7a a payment recorded (one student, siblings, overpaid), C7b a payment for a
 * closed month posted on today's date and advance applied (dues generation applies it too).
 */
final class Operations
{
    /** A posting dated in a closed month: a valid refusal of every posting operation. */
    public const string PERIOD_CLOSED = 'entry_date|ledger.period_closed';

    /** A payment's bank date in a closed month, without "post on today's date instead" (D19). */
    public const string PAYMENT_PERIOD_CLOSED = 'received_on|'.RecordPayment::PERIOD_CLOSED;

    /** A reversal dated before the journal it reverses: a valid refusal of the reverse operation. */
    public const string BEFORE_ORIGINAL = 'entry_date|ledger.reversal.before_original';

    /** @return list<Operation> */
    public static function all(): array
    {
        return [
            self::post('post a charge', payment: false, weight: 5),
            self::post('post a payment', payment: true, weight: 3),
            new Operation('reverse a document', ReverseFixtureDocument::class, 3, self::reverse(...)),
            new Operation('generate dues', GenerateDues::class, 4, self::generate(...)),
            new Operation('propose and approve a concession', ApproveConcession::class, 2, self::concession(...)),
            new Operation('record a payment', RecordPayment::class, 3, self::payment(...)),
            new Operation('record a payment for a closed month on today\'s date', RecordPayment::class, 2, self::paymentOnToday(...)),
            new Operation('apply advance', ApplyAdvance::class, 1, self::applyAdvance(...)),
            new Operation('close a month', ClosePeriod::class, 1, self::close(...)),
            new Operation('reopen a month', ReopenPeriod::class, 1, self::reopen(...)),
            new Operation('replay the previous operation', null, 2, fn (MoneyProperty $run): ?Step => $run->last === null ? null
                : new Step('replay the previous operation', "replay: {$run->last->description}", $run->last->apply, $run->last->refusals, $run->last->month, isReplay: true)),
        ];
    }

    /**
     * The Action classes the operations drive.
     *
     * @return list<string>
     */
    public static function actions(): array
    {
        return array_values(array_unique(array_filter(array_map(fn (Operation $operation): ?string => $operation->action, self::all()), is_string(...))));
    }

    /** A charge to a student, or a payment from one, on a random date of the year's first seven months. */
    private static function post(string $name, bool $payment, int $weight): Operation
    {
        return new Operation($name, PostFixtureDocument::class, $weight, function (MoneyProperty $run) use ($name, $payment): Step {
            $document = new FixtureDocument((string) Str::uuid7(), $payment, $run->pick($run->students), Money::chhetrum($run->rng->getInt(1, 2_000_000)), $run->date(), $run->cashAccountId);

            return new Step(
                $name,
                "{$name} of {$document->amount->chhetrum} for {$document->studentId} on {$document->date->toDateString()}",
                function () use ($run, $document): void {
                    $run->posted($document, app(PostFixtureDocument::class)->handle($document));
                },
                [self::PERIOD_CLOSED],
                $run->monthOf($document->date),
            );
        });
    }

    /** A posted document voided: its journal reversed, dated by the rule or on a random date. */
    private static function reverse(MoneyProperty $run): ?Step
    {
        if ($run->documents === []) {
            return null;
        }

        $id = $run->pick(array_keys($run->documents));
        $journal = $run->documents[$id]['journal'];
        $date = $run->rng->getInt(0, 1) === 0 ? null : $run->date();

        return new Step(
            'reverse a document',
            "reverse {$journal->journalNo} on ".($date?->toDateString() ?? 'the default date'),
            function () use ($run, $id, $journal, $date): void {
                app(ReverseFixtureDocument::class)->handle($journal, $date, 'Entered twice');
                $run->reversed($id);
            },
            // Dated by the rule, it lands on today when the original's month is closed: today's may be too. A random
            // date, or today, may fall before the original's date (the run dates postings up to late July).
            [self::PERIOD_CLOSED, self::BEFORE_ORIGINAL],
            $date === null ? null : $run->monthOf($date),
        );
    }

    /**
     * Dues generated for one of the real school's enrolments, as of a moving date: the run's dues date steps on up to
     * three weeks (never past today), so later instalments fall due as the run goes on; a replay generates again as
     * of the same date. A charge's day in a closed month writes nothing (GenerateDues' "no open month", a result,
     * not a refusal); every other outcome posts each new charge (P1).
     */
    private static function generate(MoneyProperty $run): Step
    {
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $run->duesDate = min($run->duesDate->addDays($run->rng->getInt(0, 21)), $today);
        $enrolment = $run->pick($run->enrolments);
        $asOf = $run->duesDate;

        return new Step('generate dues', "generate dues for {$enrolment->student_id} as of {$asOf->toDateString()}", function () use ($run, $enrolment, $asOf): void {
            app(GenerateDues::class)->handle($enrolment->id, $asOf);
            $run->generated($enrolment);
        }, [], null);
    }

    /**
     * A concession for one of the real school's enrolments, proposed by the accountant and approved by the principal:
     * of a random type, on tuition, a percent or an amount a month, from a random fee month, open or for a few months.
     * It posts nothing itself; the charges made after it carry it (P3, recorded by generated()). The same type over
     * months it already has, or a start outside the billing period, is a valid refusal.
     */
    private static function concession(MoneyProperty $run): Step
    {
        $enrolment = $run->pick($run->enrolments);
        $type = $run->pick(['Scholarship', 'Staff child', 'Sibling', 'Hardship']);
        $fixed = $run->rng->getInt(0, 2) === 0;
        $rate = $run->pick(['0.1', '0.25', '0.5', '1']);
        $amount = Money::ngultrum($run->rng->getInt(1, 16) * 1_000);
        $from = CarbonImmutable::parse('2027-02-01')->addMonths($run->rng->getInt(0, 11));
        $to = $run->rng->getInt(0, 1) === 0 ? null : $from->addMonths($run->rng->getInt(0, 3));
        $terms = $fixed ? "{$amount->format()} a month" : "{$rate}";

        return new Step('propose and approve a concession', "{$type} of {$terms} for {$enrolment->student_id} from {$from->toDateString()}".($to === null ? '' : " to {$to->toDateString()}"),
            function () use ($run, $enrolment, $type, $fixed, $rate, $amount, $from, $to): void {
                $run->signInAccountant();
                $concession = app(ProposeConcession::class)->handle(
                    $enrolment,
                    FeeConcessionType::query()->where('name', $type)->sole(),
                    FeeHead::query()->where('code', 'TUI')->sole(),
                    $fixed ? ConcessionMethod::FixedPerMonth : ConcessionMethod::Percent,
                    $fixed ? null : $rate,
                    $fixed ? $amount : null,
                    $from,
                    $to,
                    'A scholarship',
                );
                $run->signInPrincipal();
                app(ApproveConcession::class)->handle($concession);
            }, ['from_month|fees.concession.overlaps', 'from_month|fees.enrolment.month_not_billed'], null);
    }

    /**
     * A payment recorded by the accountant for the real school's students, made up as the step is picked (so a
     * replay submits the same form again and must change nothing): for one student, part or all of what they owe;
     * for two siblings at once, each part of it; or overpaid, what one owes and up to Nu. 20,000 more (advance). By
     * mBoB into the bank, or in cash, on a day of the run's months up to today, each with its own journal number. Its
     * day in a closed month is a valid refusal; every other outcome posts P6.
     */
    private static function payment(MoneyProperty $run): Step
    {
        return self::paymentOn($run, $run->date(), false);
    }

    /**
     * A payment as payment() makes them, its bank date in a month the run has closed, with "post on today's date
     * instead" (D19): entered on today's date, the bank's date kept. None while no month of the run is closed. Today's
     * month closed too is a valid refusal (only reopening helps then).
     */
    private static function paymentOnToday(MoneyProperty $run): ?Step
    {
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $closed = array_values(array_filter($run->months, fn (FiscalPeriod $month): bool => $month->fresh()?->status === PeriodStatus::Closed && $month->starts_on->lte($today)));
        if ($closed === []) {
            return null;
        }
        $on = $run->pick($closed)->starts_on->addDays($run->rng->getInt(0, 27));

        return self::paymentOn($run, $on, true);
    }

    /** A payment made up as the step is picked, on $on (never after today), with or without "post on today's date instead". */
    private static function paymentOn(MoneyProperty $run, CarbonImmutable $on, bool $postOnToday): Step
    {
        $on = min($on, CalendarDay::of(app(SchoolClock::class)->today()));
        $kind = $run->pick(['one student', 'siblings', 'overpaid']);
        $students = array_map(fn ($enrolment): string => $enrolment->student_id, $run->enrolments);
        $owed = Outstanding::perStudent();
        $pay = fn (string $student, bool $over): int => $over
            ? ($owed[$student]->chhetrum ?? 0) + $run->rng->getInt(1, 2_000_000)
            : max(1, intdiv(($owed[$student]->chhetrum ?? 0) * $run->rng->getInt(1, 100), 100));
        $lines = match ($kind) {
            'siblings' => array_map(fn (string $student): PaymentLineInput => new PaymentLineInput($student, Money::chhetrum($pay($student, false))), [$students[0], $students[1]]),
            default => [new PaymentLineInput($student = $run->pick($students), Money::chhetrum($pay($student, $kind === 'overpaid')))],
        };
        $cash = $run->rng->getInt(0, 3) === 0;
        $id = (string) Str::uuid7();
        $in = new RecordPaymentInput($id, $on, $cash ? PaymentMethod::Cash : PaymentMethod::Mbob, $cash ? $run->cashAccountId : $run->bankAccountId,
            $cash ? null : 'MB-'.strtoupper(substr(str_replace('-', '', $id), -12)), null, null, $lines, $postOnToday);
        $total = Money::sum(array_map(fn (PaymentLineInput $line): Money => $line->amount, $lines))->format();

        return new Step($postOnToday ? 'record a payment for a closed month on today\'s date' : 'record a payment', "{$kind} payment of {$total} on {$on->toDateString()}".($postOnToday ? ", posted on today's date" : ''),
            function () use ($run, $in): void {
                $run->signInAccountant();
                $run->paid(app(RecordPayment::class)->handle($in));
            },
            // The bank's month closed (without the clerk's ask); with it, today's month closed too (the books' own
            // refusal). Posted on today's date, the step touches today's month, not the bank date's: the whole school
            // is checked.
            $postOnToday ? [self::PERIOD_CLOSED] : [self::PAYMENT_PERIOD_CLOSED],
            $postOnToday ? null : $run->monthOf($on));
    }

    /**
     * One of the real school's students' advance applied to their open charges as of today (C11's Needs attention
     * does this; dues generation does it for new charges), each allocation posted (P8, recorded by recordApplied()). Nothing
     * held or nothing open is done with nothing made; today's month closed, with something to apply, is a valid
     * refusal.
     */
    private static function applyAdvance(MoneyProperty $run): Step
    {
        $enrolment = $run->pick($run->enrolments);
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('apply advance', "apply advance for {$enrolment->student_id} as of {$today->toDateString()}", function () use ($run, $enrolment, $today): void {
            $run->counts['advance applied alone'] += app(ApplyAdvance::class)->handle($enrolment->student_id, $today);
            $run->recordApplied();
        }, [self::PERIOD_CLOSED], $run->monthOf($today));
    }

    /** A month of the year's first seven closed, by the accountant. */
    private static function close(MoneyProperty $run): Step
    {
        $month = $run->pick($run->months);

        return new Step('close a month', "close {$month->starts_on->format('M Y')}", function () use ($run, $month): void {
            $run->signInAccountant();
            app(ClosePeriod::class)->handle($month);
        }, ['period|ledger.period.already_closed'], $month);
    }

    /** A closed month reopened by the principal, mostly; now and then an open one, which is refused. */
    private static function reopen(MoneyProperty $run): Step
    {
        $closed = array_values(array_filter($run->months, fn (FiscalPeriod $month): bool => $month->fresh()?->status === PeriodStatus::Closed));
        $month = $run->pick($closed === [] || $run->rng->getInt(1, 4) === 1 ? $run->months : $closed);

        return new Step('reopen a month', "reopen {$month->starts_on->format('M Y')}", function () use ($run, $month): void {
            $run->signInPrincipal();
            app(ReopenPeriod::class)->handle($month, 'A late entry');
        }, ['period|ledger.period.not_closed'], $month);
    }
}
