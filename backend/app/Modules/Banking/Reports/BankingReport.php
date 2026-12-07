<?php

declare(strict_types=1);

namespace App\Modules\Banking\Reports;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\ReportDates;
use Carbon\CarbonImmutable;

/**
 * What every banking report of design 8.1 shares (plan F4, D52): its key, its title (`banking.reports.<name>.title`)
 * and its permission, banking.report.view (the accountant, the principal, the school admin and support; never a
 * facilitator, D33); the reports by key, and the params each reads from the screen's (or a queued run's, or the
 * month-end pack's) untrusted values: `account`, the bank's ledger account id (a live bank of the school, else the
 * first), and `as_of` (a real day, else today). Each reads only through Queries (no writes, no locks) and never names a
 * bank's account number.
 */
abstract class BankingReport implements Report
{
    public const string KEY = '';

    public const string RECONCILIATION_STATEMENT = 'banking.reconciliation_statement';

    public const string UNMATCHED_ITEMS = 'banking.unmatched_items';

    /** In the order the screen lists them (and the manifest registers them). */
    public const array KEYS = [self::RECONCILIATION_STATEMENT, self::UNMATCHED_ITEMS];

    /** The params each report reads (the screen's filters; nothing else is passed to an export). */
    public const array PARAMS = [
        self::RECONCILIATION_STATEMENT => ['account', 'as_of'],
        self::UNMATCHED_ITEMS => ['account', 'as_of'],
    ];

    public function key(): string
    {
        return static::KEY;
    }

    public function title(): string
    {
        return 'banking.reports.'.substr(static::KEY, strlen('banking.')).'.title';
    }

    public function permission(): string
    {
        return BankingPermission::REPORT_VIEW;
    }

    public function period(array $params): string
    {
        ['account' => $account, 'as_of' => $asOf] = self::resolve(static::KEY, $params);
        $banks = app(BankingAccounts::class)->banks();

        return (string) __('banking.reports.as_of', ['account' => $banks[$account] ?? '', 'day' => ReportDates::dayText(CarbonImmutable::parse($asOf))]);
    }

    /**
     * $key's params with every default filled in (the first live bank; today): what the screen shows and an export is
     * given, so the audit names the bank and the day. Only the report's own params (PARAMS).
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string>|null  $banks  the live banks (ledger account id => name), when read already
     * @return array<string, string>
     */
    public static function resolve(string $key, array $params, ?array $banks = null): array
    {
        $names = self::PARAMS[$key] ?? [];
        $resolved = [];
        if (in_array('account', $names, true)) {
            $banks ??= app(BankingAccounts::class)->banks();
            $account = $params['account'] ?? null;
            $resolved['account'] = is_string($account) && array_key_exists($account, $banks) ? $account : (string) array_key_first($banks);
        }
        if (in_array('as_of', $names, true)) {
            $resolved['as_of'] = ReportDates::day($params, 'as_of', ReportDates::today())->toDateString();
        }

        return $resolved;
    }

    /**
     * The bank (its details row) and the day $params name, as resolve() reads them; null when the school has no live
     * bank, or its details row is not made yet (a report writes nothing, so it does not make one).
     *
     * @param  array<string, mixed>  $params
     * @return array{BankAccount, CarbonImmutable}|null
     */
    protected static function bankAndDay(array $params): ?array
    {
        ['account' => $account, 'as_of' => $asOf] = self::resolve(static::KEY, $params);
        $bank = $account === '' ? null : BankAccount::query()->where('ledger_account_id', $account)->first();

        return $bank === null ? null : [$bank, CarbonImmutable::parse($asOf, 'UTC')];
    }
}
