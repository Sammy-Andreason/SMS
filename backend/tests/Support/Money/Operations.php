<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Money\Money;
use Illuminate\Support\Str;
use Tests\Fixtures\Modules\FixturePosting\Actions\PostFixtureDocument;
use Tests\Fixtures\Modules\FixturePosting\Actions\ReverseFixtureDocument;
use Tests\Fixtures\Modules\FixturePosting\FixtureDocument;

/**
 * The registry of the money property generator (design 10.2, ARCHITECTURE 1.5 step 6): every operation the harness
 * picks from. Every Action that calls the Poster adds its operation here in the task that adds the Action
 * (PosterOperationsTest). B5 has no money Action yet, so the fixture module's post and reverse stand in, with the
 * ledger's own close and reopen and "replay the previous operation".
 */
final class Operations
{
    /** A posting dated in a closed month: a valid refusal of every posting operation. */
    public const string PERIOD_CLOSED = 'entry_date|ledger.period_closed';

    /** @return list<Operation> */
    public static function all(): array
    {
        return [
            self::post(payment: false),
            self::post(payment: true),
            self::reverse(),
            self::close(),
            self::reopen(),
            self::replay(),
        ];
    }

    /**
     * The Action classes the operations drive.
     *
     * @return list<string>
     */
    public static function actions(): array
    {
        $actions = [];
        foreach (self::all() as $operation) {
            $action = $operation->action();
            if ($action !== null && ! in_array($action, $actions, true)) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    /** A charge to a student, or a payment from one, on a random date of the year's first seven months. */
    private static function post(bool $payment): Operation
    {
        return new class($payment) implements Operation
        {
            public function __construct(private bool $payment) {}

            public function name(): string
            {
                return $this->payment ? 'post a payment' : 'post a charge';
            }

            public function action(): string
            {
                return PostFixtureDocument::class;
            }

            public function weight(): int
            {
                return $this->payment ? 3 : 5;
            }

            public function next(MoneyProperty $run): Step
            {
                $document = new FixtureDocument(
                    (string) Str::uuid7(),
                    $this->payment,
                    $run->pick($run->students),
                    Money::chhetrum($run->rng->getInt(1, 2_000_000)),
                    $run->date(),
                    $run->cashAccountId,
                );

                return new Step(
                    $this->name(),
                    "{$this->name()} of {$document->amount->chhetrum} for {$document->studentId} on {$document->date->toDateString()}",
                    function () use ($run, $document): void {
                        $run->posted($document, app(PostFixtureDocument::class)->handle($document));
                    },
                    [Operations::PERIOD_CLOSED],
                );
            }
        };
    }

    /** A posted document voided: its journal reversed, dated by the rule or on a random date. */
    private static function reverse(): Operation
    {
        return new class implements Operation
        {
            public function name(): string
            {
                return 'reverse a document';
            }

            public function action(): string
            {
                return ReverseFixtureDocument::class;
            }

            public function weight(): int
            {
                return 3;
            }

            public function next(MoneyProperty $run): ?Step
            {
                if ($run->documents === []) {
                    return null;
                }

                $id = $run->pick(array_keys($run->documents));
                $journal = $run->documents[$id]['journal'];
                $date = $run->rng->getInt(0, 1) === 0 ? null : $run->date();

                return new Step(
                    $this->name(),
                    "{$this->name()} {$journal->journalNo} on ".($date?->toDateString() ?? 'the default date'),
                    function () use ($run, $id, $journal, $date): void {
                        app(ReverseFixtureDocument::class)->handle($journal, $date, 'Entered twice');
                        $run->reversed($id);
                    },
                    // Dated by the rule, it lands on today when the original's month is closed: today's may be too.
                    [Operations::PERIOD_CLOSED],
                );
            }
        };
    }

    /** A month of the year's first seven closed, by the accountant. */
    private static function close(): Operation
    {
        return new class implements Operation
        {
            public function name(): string
            {
                return 'close a month';
            }

            public function action(): string
            {
                return ClosePeriod::class;
            }

            public function weight(): int
            {
                return 1;
            }

            public function next(MoneyProperty $run): Step
            {
                $month = $run->pick($run->months);

                return new Step($this->name(), "{$this->name()}: {$month->starts_on->format('M Y')}", function () use ($run, $month): void {
                    $run->signInAccountant();
                    app(ClosePeriod::class)->handle($month);
                }, ['period|ledger.period.already_closed']);
            }
        };
    }

    /** A month reopened, by the principal. */
    private static function reopen(): Operation
    {
        return new class implements Operation
        {
            public function name(): string
            {
                return 'reopen a month';
            }

            public function action(): string
            {
                return ReopenPeriod::class;
            }

            public function weight(): int
            {
                return 1;
            }

            public function next(MoneyProperty $run): Step
            {
                // A closed month, mostly; now and then an open one, which is refused.
                $closed = array_values(array_filter($run->months, fn (FiscalPeriod $month): bool => $month->fresh()?->status === PeriodStatus::Closed));
                $month = $run->pick($closed === [] || $run->rng->getInt(1, 4) === 1 ? $run->months : $closed);

                return new Step($this->name(), "{$this->name()}: {$month->starts_on->format('M Y')}", function () use ($run, $month): void {
                    $run->signInPrincipal();
                    app(ReopenPeriod::class)->handle($month, 'A late entry');
                }, ['period|ledger.period.not_closed']);
            }
        };
    }

    /** The previous step again, unchanged: it must change nothing (design 10.2, property 8). */
    private static function replay(): Operation
    {
        return new class implements Operation
        {
            public function name(): string
            {
                return 'replay the previous operation';
            }

            public function action(): ?string
            {
                return null;
            }

            public function weight(): int
            {
                return 2;
            }

            public function next(MoneyProperty $run): ?Step
            {
                return $run->last === null ? null : new Step($this->name(), "replay: {$run->last->description}", $run->last->apply, $run->last->refusals, isReplay: true);
            }
        };
    }
}
