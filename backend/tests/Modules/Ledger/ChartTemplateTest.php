<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Audit\Models\AuditEvent;

/**
 * The standard school chart of the design's §3.11, written out here by hand (not read from the template), so a row
 * dropped, renamed or retyped in the template fails: code => [name, type, parent code or null, postable]. (PHP keys
 * an array by the int of a numeric string, so the codes are int keys here and in chartByCode.)
 *
 * @return array<int, array{0: string, 1: AccountType, 2: string|null, 3: bool}>
 */
function standardChart(): array
{
    $a = AccountType::Asset;
    $l = AccountType::Liability;
    $e = AccountType::Equity;
    $i = AccountType::Income;
    $x = AccountType::Expense;

    return [
        '1000' => ['Cash and bank', $a, null, false],
        '1010' => ['Cash on hand', $a, '1000', true],
        '1020' => ['Petty cash', $a, '1000', true],
        '1100' => ['Bank account 1', $a, '1000', true],
        '1200' => ['Fees receivable', $a, null, true],
        '1300' => ['Advances and deposits paid', $a, null, true],
        '1400' => ['Other receivables', $a, null, true],
        '1500' => ['Fixed assets', $a, null, false],
        '1510' => ['Furniture and equipment', $a, '1500', true],
        '1520' => ['Computers', $a, '1500', true],
        '1530' => ['Vehicles', $a, '1500', true],
        '1540' => ['Buildings and improvements', $a, '1500', true],
        '1590' => ['Accumulated depreciation', $a, '1500', true],
        '2000' => ['Accounts payable', $l, null, true],
        '2100' => ['Fees received in advance', $l, null, true],
        '2200' => ['Tax deducted at source payable', $l, null, true],
        '2300' => ['Salaries payable', $l, null, true],
        '2310' => ['Statutory deductions payable', $l, null, false],
        '2400' => ['Refundable deposits held', $l, null, true],
        '2500' => ['Loans', $l, null, true],
        '3000' => ["Owner's capital", $e, null, true],
        '3100' => ['Accumulated surplus', $e, null, true],
        '3900' => ['Opening balance equity', $e, null, true],
        '4000' => ['Fee income', $i, null, false],
        '4010' => ['Tuition fees', $i, '4000', true],
        '4020' => ['Admission fees', $i, '4000', true],
        '4030' => ['Development fees', $i, '4000', true],
        '4040' => ['Hostel fees', $i, '4000', true],
        '4050' => ['Mess fees', $i, '4000', true],
        '4060' => ['Enrichment program fees', $i, '4000', true],
        '4090' => ['Miscellaneous fee income', $i, '4000', true],
        '4100' => ['Fee concessions and scholarships', $i, null, true],
        '4200' => ['Other income', $i, null, false],
        '4210' => ['Bank interest', $i, '4200', true],
        '4220' => ['Donations and grants', $i, '4200', true],
        '4290' => ['Sundry income', $i, '4200', true],
        '5000' => ['Staff costs', $x, null, false],
        '5010' => ['Salaries', $x, '5000', true],
        '5020' => ['Allowances', $x, '5000', true],
        '5030' => ['Employer contributions', $x, '5000', true],
        '5040' => ['Staff training and welfare', $x, '5000', true],
        '5100' => ['Teaching and learning', $x, null, false],
        '5110' => ['Books and learning materials', $x, '5100', true],
        '5120' => ['Stationery and printing', $x, '5100', true],
        '5130' => ['Activities and events', $x, '5100', true],
        '5140' => ['Enrichment program costs', $x, '5100', true],
        '5200' => ['Premises', $x, null, false],
        '5210' => ['Rent', $x, '5200', true],
        '5220' => ['Electricity and water', $x, '5200', true],
        '5230' => ['Repairs and maintenance', $x, '5200', true],
        '5240' => ['Cleaning and security', $x, '5200', true],
        '5300' => ['Hostel and mess', $x, null, false],
        '5310' => ['Food and provisions', $x, '5300', true],
        '5320' => ['Hostel running costs', $x, '5300', true],
        '5400' => ['Administration', $x, null, false],
        '5410' => ['Telephone and internet', $x, '5400', true],
        '5420' => ['Software and subscriptions', $x, '5400', true],
        '5430' => ['Travel and transport', $x, '5400', true],
        '5440' => ['Professional and audit fees', $x, '5400', true],
        '5450' => ['Licences and renewals', $x, '5400', true],
        '5460' => ['Bank charges', $x, '5400', true],
        '5490' => ['Sundry expenses', $x, '5400', true],
        '5500' => ['Bad debts written off', $x, null, true],
        '5600' => ['Depreciation', $x, null, true],
    ];
}

/** @return array<int, LedgerAccount> code => account, of the current school */
function chartByCode(): array
{
    /** @var array<int, LedgerAccount> */
    return LedgerAccount::query()->orderBy('code')->get()->keyBy('code')->all();
}

it('applies the template once', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();

        expect(refusedWith(fn () => app(ApplyChartTemplate::class)->handle()))->toBe('chart|ledger.chart.already_applied')
            ->and(LedgerAccount::query()->count())->toBe(64)
            ->and(AccountMapping::query()->count())->toBe(8)
            ->and(AuditEvent::query()->where('action', 'ledger.template.applied')->count())->toBe(1);

        // A chart the school started by hand is never overwritten by the template either.
        LedgerAccount::query()->where('code', '!=', '5600')->get()->each(fn (LedgerAccount $account) => $account->forceFill(['code' => 'x'.$account->code])->save());
        expect(refusedWith(fn () => app(ApplyChartTemplate::class)->handle()))->toBe('chart|ledger.chart.already_applied');
    });
});

it('copies every account, group and mapping of the standard chart', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();
        $chart = chartByCode();

        $actual = [];
        foreach ($chart as $code => $account) {
            $parent = $account->parent_id === null ? null : LedgerAccount::query()->findOrFail($account->parent_id)->code;
            $actual[$code] = [$account->name, $account->type, $parent, $account->is_postable];
        }
        expect($actual)->toEqual(standardChart());

        $mappings = AccountMapping::query()->with('account')->get()
            ->mapWithKeys(fn (AccountMapping $mapping): array => [$mapping->mapping_key => $mapping->account->code])->sortKeys()->all();
        expect($mappings)->toBe([
            'banking.charges' => '5460',
            'banking.interest' => '4210',
            'fees.advance' => '2100',
            'fees.bad_debts' => '5500',
            'fees.receivable' => '1200',
            'ledger.opening_equity' => '3900',
            'payables.payable' => '2000',
            'payables.tax_withheld' => '2200',
        ]);

        // Every account is the school's own and live; nothing is archived.
        expect(array_filter($chart, fn (LedgerAccount $account): bool => $account->archived_at !== null))->toBe([]);
    });
});

it('marks money, control and party accounts as the template says', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();
        $chart = chartByCode();

        $money = array_filter(array_map(fn (LedgerAccount $account): ?string => $account->money_kind?->value, $chart));
        expect($money)->toBe(['1010' => 'cash', '1020' => 'petty_cash', '1100' => 'bank']);

        $control = array_map(fn (LedgerAccount $account): ?string => $account->party_kind?->value, array_filter($chart, fn (LedgerAccount $account): bool => $account->is_control));
        expect($control)->toBe(['1200' => 'student', '2000' => 'supplier', '2100' => 'student', '2300' => 'staff'])
            ->and(array_keys(array_filter($chart, fn (LedgerAccount $account): bool => $account->party_kind !== null)))->toBe([1200, 2000, 2100, 2300]);

        $keys = array_filter(array_map(fn (LedgerAccount $account): ?string => $account->system_key, $chart));
        expect($keys)->toBe([
            '1000' => 'ledger.bank_group',
            '3100' => 'ledger.accumulated_surplus',
            '4010' => 'fees.income.tuition',
            '4020' => 'fees.income.admission',
            '4030' => 'fees.income.development',
            '4040' => 'fees.income.hostel',
            '4050' => 'fees.income.mess',
            '4060' => 'fees.income.enrichment',
            '4090' => 'fees.income.miscellaneous',
            '4100' => 'fees.concessions',
        ]);

        // D36: every income and expense account is operating unless noted; fixed assets invest, loans and capital
        // finance; the working-capital accounts are operating; money accounts and non-cash equity have none.
        $flow = fn (int|string $code): ?CashFlowActivity => ($chart[(int) $code] ?? throw new LogicException("No account {$code}"))->cash_flow_activity;
        foreach ($chart as $code => $account) {
            if (in_array($account->type, [AccountType::Income, AccountType::Expense], true)) {
                expect($flow($code))->toBe(CashFlowActivity::Operating, (string) $code);
            }
        }
        foreach (['1500', '1510', '1520', '1530', '1540', '1590'] as $code) {
            expect($flow($code))->toBe(CashFlowActivity::Investing, $code);
        }
        foreach (['2500', '3000'] as $code) {
            expect($flow($code))->toBe(CashFlowActivity::Financing, $code);
        }
        foreach (['1200', '1300', '1400', '2000', '2100', '2200', '2300', '2310', '2400'] as $code) {
            expect($flow($code))->toBe(CashFlowActivity::Operating, $code);
        }
        foreach (['1000', '1010', '1020', '1100', '3100', '3900'] as $code) {
            expect($flow($code))->toBeNull($code);
        }

        // D47 and D48: neither has a posting source, but both are postable: the opening journal carries the old
        // books' surplus (so 3900 can reach zero, design 3.16), and depreciation is a manual journal.
        $surplus = $chart[3100] ?? throw new LogicException('No account 3100');
        $depreciation = $chart[1590] ?? throw new LogicException('No account 1590');
        expect($surplus->is_postable)->toBeTrue()
            ->and($surplus->system_key)->toBe('ledger.accumulated_surplus')
            ->and($depreciation->is_postable)->toBeTrue()
            ->and($depreciation->system_key)->toBeNull();
    });
});
