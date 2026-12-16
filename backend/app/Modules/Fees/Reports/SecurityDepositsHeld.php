<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\ClassesOn;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\People\Models\Student;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * Security deposits held (pilot plan B2.6, spec 4.1), as of today. With `show` = `held` (the default): a row per
 * student who holds or ever held a deposit (one not voided), with their admission number, their class today, what was
 * received, what was released (the damages and fees kept, and the refunds paid) and what is held, in admission order;
 * then the total held, the balance of the `fees.deposit` account in the books, and the difference, which must be
 * nothing (a manual journal on the account, or a release the books took otherwise, shows there: printed, never hidden).
 * A school with no deposits account shows nothing in the books.
 *
 * With `show` = `none`, offered only while the school has a standard amount (`fees.deposit.amount`): the students with
 * an active enrolment and no deposit, each with the standard amount expected, and their number and total.
 */
final class SecurityDepositsHeld extends FeeReport
{
    public const string KEY = FeeReports::DEPOSITS_HELD;

    /** The students who hold or held a deposit. */
    public const string HELD = 'held';

    /** The active students with no deposit yet. */
    public const string NONE = 'none';

    public function period(array $params): string
    {
        return FeeReports::dayText(app(SchoolClock::class)->today());
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.deposits_held.student'),
            Column::make('admission_no', 'fees.reports.deposits_held.admission_no'),
            Column::make('class', 'fees.reports.deposits_held.class'),
            Column::make('received', 'fees.reports.deposits_held.received'),
            Column::make('released', 'fees.reports.deposits_held.released'),
            Column::make('held', 'fees.reports.deposits_held.held'),
            Column::make('expected', 'fees.reports.deposits_held.expected'),
        ];
    }

    public function rows(array $params): iterable
    {
        $today = app(SchoolClock::class)->today();
        $standard = app(Settings::class)->moneyOrNull('fees.deposit.amount');
        if (self::show($params) === self::NONE && $standard !== null) {
            $ids = DepositsHeld::activeWithNone();
            yield from self::students($ids, $today, fn (string $id): array => ['expected' => $standard]);
            yield ['name' => (string) __('fees.reports.total'), 'admission_no' => (string) count($ids), 'expected' => $standard->times(count($ids))];

            return;
        }

        $ledger = DepositsHeld::ledger();
        yield from self::students(array_keys($ledger), $today, fn (string $id): array => [
            'received' => $ledger[$id]['received'], 'released' => $ledger[$id]['released'], 'held' => $ledger[$id]['received']->minusAllowingNegative($ledger[$id]['released']),
        ]);
        $total = Money::sum(array_map(fn (array $figures): Money => $figures['received']->minusAllowingNegative($figures['released']), $ledger));
        $account = app(ChartAccounts::class)->idForMapping(DepositReceived::HELD);
        $books = $account === null ? Money::zero() : app(AccountTotals::class)->balance($account, $today);
        yield ['name' => (string) __('fees.reports.deposits_held.total'), 'held' => $total];
        yield ['name' => (string) __('fees.reports.deposits_held.books'), 'held' => $books];
        yield ['name' => (string) __('fees.reports.deposits_held.difference'), 'held' => $total->minusAllowingNegative($books)];
    }

    /**
     * The choices of `show` the school has: "students with no deposit yet" only while it has a standard amount.
     *
     * @return list<string>
     */
    public static function choices(): array
    {
        return app(Settings::class)->moneyOrNull('fees.deposit.amount') === null ? [self::HELD] : [self::HELD, self::NONE];
    }

    /**
     * $params' `show` when it is one of the school's choices, else `held`.
     *
     * @param  array<string, mixed>  $params
     */
    public static function show(array $params): string
    {
        $show = $params['show'] ?? null;

        return is_string($show) && in_array($show, self::choices(), true) ? $show : self::HELD;
    }

    /**
     * A row per student of $ids, in admission order, with their name, number and class today, and $figures of theirs.
     *
     * @param  list<string>  $ids
     * @param  callable(string): array<string, Money>  $figures
     * @return iterable<array<string, scalar|Money|null>>
     */
    private static function students(array $ids, CarbonImmutable $today, callable $figures): iterable
    {
        $classes = ClassesOn::of($ids, $today);
        foreach (Student::query()->whereKey($ids)->orderBy('admission_no')->orderBy('id')->get() as $student) {
            yield ['name' => $student->fullName(), 'admission_no' => $student->admission_no, 'class' => $classes[$student->id]['name'] ?? '', ...$figures($student->id)];
        }
    }
}
