<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Modules\Ledger\Calculation\RunningBalance;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Money\Money;
use App\Platform\Ui\PartyLabels;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The general ledger of one account (design 7.2, 8.1): `account` (an account of the school that takes entries) from
 * `from` to `to`, only `party`'s lines when the account is a control account and a party is given. The opening
 * balance, each line with its running balance (RunningBalance, signed by the account's normal side: below zero is
 * against it) and its party's name beside the id, then the closing balance with the range's debits and credits. Each line carries its `journal_id`,
 * which the screen links to the journal. Longer than a month, it is a heavy export (the screen queues it).
 */
final class GeneralLedger extends LedgerReport
{
    public const string KEY = 'ledger.general_ledger';

    /** How many lines' parties are named in one ask (PartyLabels), as the lines stream. */
    private const int NAMED_TOGETHER = 500;

    public function period(array $params): string
    {
        $chosen = self::chosen($params);

        return $chosen === null ? '' : self::periodOf($chosen);
    }

    /**
     * The period of what chosen() resolved: the account and the range.
     *
     * @param  array{account: LedgerAccount, from: CarbonImmutable, to: CarbonImmutable, party: PartyRef|null}  $chosen
     */
    public static function periodOf(array $chosen): string
    {
        $range = (string) __('ledger.reports.range', ['from' => LedgerText::day($chosen['from']), 'to' => LedgerText::day($chosen['to'])]);

        return $chosen['account']->label().', '.$range;
    }

    public function columns(): array
    {
        return [
            Column::make('entry_date', 'ledger.general.date'),
            Column::make('journal_no', 'ledger.general.journal'),
            Column::make('description', 'ledger.general.description'),
            Column::make('party', 'ledger.general.party_name'),
            Column::make('party_id', 'ledger.general.party'),
            Column::make('debit', 'ledger.trial.debit'),
            Column::make('credit', 'ledger.trial.credit'),
            Column::make('balance', 'ledger.general.balance'),
        ];
    }

    public function rows(array $params): iterable
    {
        $chosen = self::chosen($params);

        return $chosen === null ? [] : self::rowsOf($chosen);
    }

    /**
     * The rows of what chosen() resolved, so a screen that resolved it reads them without resolving it again.
     *
     * @param  array{account: LedgerAccount, from: CarbonImmutable, to: CarbonImmutable, party: PartyRef|null}  $chosen
     * @return iterable<array<string, scalar|Money|null>>
     */
    public static function rowsOf(array $chosen): iterable
    {
        $account = $chosen['account'];
        $ledger = BalanceReads::ledger($account, $chosen['from'], $chosen['to'], $chosen['party']);

        yield ['entry_date' => LedgerText::day($chosen['from']), 'description' => (string) __('ledger.general.opening'), 'balance' => $ledger['opening']];

        $running = new RunningBalance;
        $debits = Money::zero();
        $credits = Money::zero();
        $batch = [];
        foreach ($running->over($account->type, $ledger['opening'], $ledger['lines']) as ['line' => $line, 'balance' => $balance]) {
            $debits = $debits->plus($line['debit']);
            $credits = $credits->plus($line['credit']);
            $batch[] = [...$line, 'entry_date' => LedgerText::day($line['entry_date']), 'balance' => $balance];

            if (count($batch) === self::NAMED_TOGETHER) {
                foreach (self::named($batch, $account) as $row) {
                    yield $row;
                }
                $batch = [];
            }
        }
        foreach (self::named($batch, $account) as $row) {
            yield $row;
        }

        yield [
            'entry_date' => LedgerText::day($chosen['to']),
            'description' => (string) __('ledger.general.closing'),
            'debit' => $debits,
            'credit' => $credits,
            'balance' => $running->closing(),
        ];
    }

    /**
     * $rows, each with its party's name (`party`, PartyLabels), all named in one ask.
     *
     * @param  list<array{party_id: string|null, ...}>  $rows
     * @return list<array<string, scalar|Money|null>>
     */
    private static function named(array $rows, LedgerAccount $account): array
    {
        $ids = array_values(array_filter(array_column($rows, 'party_id'), is_string(...)));
        $names = $account->party_kind === null || $ids === [] ? [] : app(PartyLabels::class)->for($account->party_kind->value, $ids);

        $named = [];
        foreach ($rows as $row) {
            $named[] = [...$row, 'party' => $row['party_id'] === null ? null : ($names[$row['party_id']] ?? null)];
        }

        return $named;
    }

    /**
     * What $params choose: the account (none when `account` is not one of the school's accounts that take entries),
     * the range, and the party (only on a control account, else none).
     *
     * @param  array<string, mixed>  $params
     * @return array{account: LedgerAccount, from: CarbonImmutable, to: CarbonImmutable, party: PartyRef|null}|null
     */
    public static function chosen(array $params): ?array
    {
        $id = $params['account'] ?? null;
        $account = is_string($id) && Str::isUuid($id) ? LedgerAccount::query()->where('is_postable', true)->find($id) : null;
        if ($account === null) {
            return null;
        }

        $to = self::to($params);
        $partyId = $params['party'] ?? null;
        $party = $account->party_kind !== null && is_string($partyId) && Str::isUuid($partyId) ? new PartyRef($account->party_kind, $partyId) : null;

        return ['account' => $account, 'from' => self::from($params, $to), 'to' => $to, 'party' => $party];
    }

    /**
     * Whether $params cover more than one month: the export is then made by a queued run.
     *
     * @param  array<string, mixed>  $params
     */
    public static function isHeavy(array $params): bool
    {
        $to = self::to($params);

        return self::from($params, $to)->lessThan($to->subMonthNoOverflow());
    }
}
