<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\NameMoneyAccount;
use App\Modules\Ledger\Actions\RestoreAccount;
use App\Modules\Ledger\Contracts\AccountOption;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\JournalAccountUsage;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Money\Money;
use App\Platform\Tenancy\MissingSchoolContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\LedgerChart;

it('a mapped account cannot be archived', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();
        $archive = app(ArchiveAccount::class);

        foreach (['1200', '2100', '3900', '5460', '4210'] as $code) {
            expect(refusedWith(fn () => $archive->handle(LedgerChart::account($code))))->toBe('account|ledger.account.in_use', $code)
                ->and(LedgerChart::account($code)->archived_at)->toBeNull();
        }

        // An account nothing uses is archived, audited as such, and restored.
        $archive->handle(LedgerChart::account('1300'));
        expect(LedgerChart::account('1300')->archived_at)->not->toBeNull()
            ->and(AuditEvent::query()->where('subject_id', LedgerChart::account('1300')->id)->pluck('action')->all())->toContain('ledger.account.archived');

        app(RestoreAccount::class)->handle(LedgerChart::account('1300'));
        expect(LedgerChart::account('1300')->archived_at)->toBeNull()
            ->and(AuditEvent::query()->where('subject_id', LedgerChart::account('1300')->id)->pluck('action')->all())->toContain('ledger.account.restored');

        // A group with a live account under it stays; one whose accounts are all archived may go, and comes back
        // only before them (an account is never restored under an archived group).
        expect(refusedWith(fn () => $archive->handle(LedgerChart::account('5300'))))->toBe('account|ledger.account.has_children');
        $archive->handle(LedgerChart::account('5310'));
        $archive->handle(LedgerChart::account('5320'));
        $archive->handle(LedgerChart::account('5300'));
        expect(refusedWith(fn () => app(RestoreAccount::class)->handle(LedgerChart::account('5310'))))->toBe('account|ledger.account.parent_archived');
        app(RestoreAccount::class)->handle(LedgerChart::account('5300'));
        app(RestoreAccount::class)->handle(LedgerChart::account('5310'));
        expect(LedgerChart::account('5310')->archived_at)->toBeNull();
    });
});

it('an account a module reports as used cannot be archived', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();
        $tuition = LedgerChart::account('4010');

        // As a fee head will report its income account (Fees, C1).
        app()->instance('tests.ledger.usage', new class($tuition->id) implements AccountUsage
        {
            public function __construct(private string $used) {}

            public function usesAccount(string $accountId): bool
            {
                return $accountId === $this->used;
            }
        });
        app()->tag(['tests.ledger.usage'], 'ledger.account_usage');

        expect(refusedWith(fn () => app(ArchiveAccount::class)->handle($tuition)))->toBe('account|ledger.account.in_use')
            ->and(LedgerChart::account('4010')->archived_at)->toBeNull();

        // A system-key account no module reports may be archived (a school with no hostel).
        app(ArchiveAccount::class)->handle(LedgerChart::account('4040'));
        expect(LedgerChart::account('4040')->archived_at)->not->toBeNull()
            ->and(app(ChartAccounts::class)->idForSystemKey('fees.income.hostel'))->toBeNull()
            ->and(app(ChartAccounts::class)->idForSystemKey('fees.income.tuition'))->toBe($tuition->id);
    });
});

it('an account with journal lines cannot be archived', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();
        $other = LedgerChart::account('1400');
        $period = FiscalPeriod::factory()->create();
        LedgerChart::switchOverOn($period->starts_on->toDateString());
        $journal = Journal::factory()->forPeriod($period)->numbered()->create();
        JournalLine::factory()->create(['journal_id' => $journal->id, 'account_id' => $other->id]);
        JournalLine::factory()->create(['journal_id' => $journal->id, 'account_id' => LedgerChart::account('4290')->id, 'debit_amount' => Money::zero(), 'credit_amount' => Money::chhetrum(100)]);

        // Posted to, it is in use, whatever its balance; an account never posted to may go.
        expect(refusedWith(fn () => app(ArchiveAccount::class)->handle($other)))->toBe('account|ledger.account.in_use')
            ->and(LedgerChart::account('1400')->archived_at)->toBeNull()
            ->and(app(JournalAccountUsage::class)->usesAccount(LedgerChart::account('4290')->id))->toBeTrue()
            ->and(app(JournalAccountUsage::class)->usesAccount(LedgerChart::account('4220')->id))->toBeFalse();
        app(ArchiveAccount::class)->handle(LedgerChart::account('4220'));
        expect(LedgerChart::account('4220')->archived_at)->not->toBeNull();
    });
});

it('money kind only on postable asset accounts', function (): void {
    [$a] = twoSchools();

    // As sms_app, the default connection: the database refuses what an Action might let through.
    inSchool($a, function (): void {
        expectViolation(fn () => LedgerAccount::factory()->create(['type' => AccountType::Income, 'money_kind' => MoneyKind::Bank]), 'ledger_accounts_money_kind_on_postable_asset');
        expectViolation(fn () => LedgerAccount::factory()->create(['type' => AccountType::Asset, 'is_postable' => false, 'money_kind' => MoneyKind::Cash]), 'ledger_accounts_money_kind_on_postable_asset');
        expectViolation(fn () => LedgerAccount::factory()->create(['type' => AccountType::Asset, 'party_kind' => PartyKind::Student]), 'ledger_accounts_party_kind_on_control');

        $bank = LedgerAccount::factory()->create(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Bank]);
        expect($bank->money_kind)->toBe(MoneyKind::Bank);

        expectViolation(fn () => LedgerAccount::factory()->create(['code' => $bank->code]), 'ledger_accounts_school_id_code_unique');
        LedgerAccount::factory()->create(['system_key' => 'tests.key']);
        expectViolation(fn () => LedgerAccount::factory()->create(['system_key' => 'tests.key']), 'ledger_accounts_school_id_system_key_unique');
    });
});

it('adds a second bank account with the next free code', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        expect(refusedWith(fn () => app(AddBankAccount::class)->handle('BoB current')))->toBe('chart|ledger.chart.not_applied');

        app(ApplyChartTemplate::class)->handle();
        $add = app(AddBankAccount::class);

        $second = $add->handle(' BoB current ');
        $third = $add->handle('BNB savings');

        expect($second->code)->toBe('1110')
            ->and($second->name)->toBe('BoB current')
            ->and($second->type)->toBe(AccountType::Asset)
            ->and($second->money_kind)->toBe(MoneyKind::Bank)
            ->and($second->is_postable)->toBeTrue()
            ->and($second->is_control)->toBeFalse()
            ->and($second->parent_id)->toBe(LedgerChart::account('1000')->id)
            ->and($third->code)->toBe('1120')
            ->and(refusedWith(fn () => $add->handle('  ')))->toBe('name|ledger.account.name_required');

        // A gap is filled first; when 1100 to 1190 are taken, the codes between them are used.
        $second->forceFill(['code' => '1150'])->save();
        expect($add->handle('Gap')->code)->toBe('1110');
        foreach (['1130', '1140', '1160', '1170', '1180', '1190'] as $code) {
            LedgerAccount::factory()->create(['code' => $code, 'type' => AccountType::Asset]);
        }
        expect($add->handle('Ninth')->code)->toBe('1101');

        // The bank group is found by its system key, whatever its code; an archived group takes no new bank.
        LedgerChart::account('1000')->forceFill(['code' => '1001'])->save();
        expect($add->handle('Renumbered')->parent_id)->toBe(LedgerChart::account('1001')->id);

        // Books setup names the template's bank account; only a money account may be renamed this way.
        $named = app(NameMoneyAccount::class)->handle(LedgerChart::account('1100'), ' Bank of Bhutan current ');
        expect($named->name)->toBe('Bank of Bhutan current')
            ->and(LedgerChart::account('1100')->name)->toBe('Bank of Bhutan current')
            ->and(refusedWith(fn () => app(NameMoneyAccount::class)->handle(LedgerChart::account('1200'), 'Debtors')))->toBe('account|ledger.account.not_money')
            ->and(refusedWith(fn () => app(NameMoneyAccount::class)->handle(LedgerChart::account('1010'), '')))->toBe('name|ledger.account.name_required');

        // An archived money account is not renamed; an archived bank group takes no new bank account.
        LedgerAccount::query()->where('parent_id', LedgerChart::account('1001')->id)->get()->each(fn (LedgerAccount $money) => app(ArchiveAccount::class)->handle($money));
        expect(refusedWith(fn () => app(NameMoneyAccount::class)->handle(LedgerChart::account('1010'), 'Till')))->toBe('account|ledger.account.archived');
        app(ArchiveAccount::class)->handle(LedgerChart::account('1001'));
        expect(refusedWith(fn () => $add->handle('Late')))->toBe('chart|ledger.account.bank_group_archived');
    });

    // Without a school, nothing is looked up at all.
    expect(fn () => app(AddBankAccount::class)->handle('BoB current'))->toThrow(MissingSchoolContext::class);
});

it('re-reads and locks the account before archiving or restoring it', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();

        // A copy loaded before its account was mapped is still refused: the checks run on the locked row.
        $stale = LedgerChart::account('1300');
        AccountMapping::factory()->create(['mapping_key' => 'tests.advances', 'account_id' => $stale->id]);
        $locks = lockingSelects(fn () => expect(refusedWith(fn () => app(ArchiveAccount::class)->handle($stale)))->toBe('account|ledger.account.in_use'));
        expect($locks)->not->toBeEmpty()->and($locks[0])->toContain('"ledger_accounts"');

        $archive = LedgerChart::account('1400');
        $locks = lockingSelects(fn () => app(ArchiveAccount::class)->handle($archive));
        expect($locks)->not->toBeEmpty();
        $locks = lockingSelects(fn () => app(RestoreAccount::class)->handle(LedgerChart::account('1400')));
        expect($locks)->not->toBeEmpty()->and(LedgerChart::account('1400')->archived_at)->toBeNull();
    });
});

it('restores an account with its group held, so an archive of the group cannot cross it', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();
        app(ArchiveAccount::class)->handle(LedgerChart::account('5310'));
        $group = LedgerChart::account('5300');

        // M9: the group is read FOR SHARE, so an ArchiveAccount of it (FOR UPDATE, then a look for live accounts)
        // waits for the restore and then sees the account live, or the restore waits and sees the group archived.
        $shared = [];
        DB::listen(function (QueryExecuted $query) use (&$shared): void {
            if (str_contains($query->sql, 'for share')) {
                $shared[] = $query->bindings;
            }
        });
        app(RestoreAccount::class)->handle(LedgerChart::account('5310'));

        expect(array_filter($shared, fn (array $bindings): bool => in_array($group->id, $bindings, true)))->not->toBeEmpty()
            ->and(LedgerChart::account('5310')->archived_at)->toBeNull();
    });
});

it('answers which accounts are postable, for pickers and posting', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();
        $chart = app(ChartAccounts::class);

        $equity = $chart->postable(AccountType::Equity);
        expect(array_map(fn (AccountOption $option): string => $option->code.' '.$option->name, $equity))->toBe(["3000 Owner's capital", '3100 Accumulated surplus', '3900 Opening balance equity'])
            ->and($equity[0]->id)->toBe(LedgerChart::account('3000')->id)
            ->and($chart->idForMapping('fees.receivable'))->toBe(LedgerChart::account('1200')->id)
            ->and($chart->idForMapping('payroll.net_pay_payable'))->toBeNull()
            ->and($chart->idForSystemKey('fees.concessions'))->toBe(LedgerChart::account('4100')->id)
            ->and($chart->isPostable(LedgerChart::account('1200')->id))->toBeTrue()
            ->and($chart->isPostable(LedgerChart::account('1200')->id, AccountType::Asset))->toBeTrue()
            ->and($chart->isPostable(LedgerChart::account('1200')->id, AccountType::Liability))->toBeFalse()
            ->and($chart->isPostable(LedgerChart::account('1000')->id))->toBeFalse()
            ->and($chart->isPostable(LedgerChart::account('2310')->id))->toBeFalse()
            ->and($chart->isPostable('not-a-uuid'))->toBeFalse();

        app(ArchiveAccount::class)->handle(LedgerChart::account('1300'));
        expect($chart->isPostable(LedgerChart::account('1300')->id))->toBeFalse()
            ->and(array_map(fn (AccountOption $option): string => $option->code, $chart->postable(AccountType::Asset)))->not->toContain('1300');
    });
});

it('keeps one school\'s chart from another', function (): void {
    [$a, $b] = twoSchools();

    $receivableOfA = inSchool($a, function (): string {
        app(ApplyChartTemplate::class)->handle();

        return LedgerChart::account('1200')->id;
    });

    inSchool($b, function () use ($receivableOfA): void {
        $chart = app(ChartAccounts::class);

        expect(LedgerAccount::query()->count())->toBe(0)
            ->and($chart->idForMapping('fees.receivable'))->toBeNull()
            ->and($chart->isPostable($receivableOfA))->toBeFalse()
            ->and($chart->postable(AccountType::Asset))->toBe([]);

        // B's own chart is applied on its own, with the same codes, and answers with its own accounts.
        app(ApplyChartTemplate::class)->handle();
        expect(LedgerChart::account('1200')->id)->not->toBe($receivableOfA)
            ->and($chart->idForMapping('fees.receivable'))->toBe(LedgerChart::account('1200')->id)
            ->and($chart->isPostable($receivableOfA))->toBeFalse()
            ->and(app(AddBankAccount::class)->handle('BoB current')->code)->toBe('1110');
    });

    inSchool($a, fn () => expect(LedgerAccount::query()->count())->toBe(64));
});
