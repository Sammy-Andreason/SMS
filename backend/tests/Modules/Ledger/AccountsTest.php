<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\NameMoneyAccount;
use App\Modules\Ledger\Actions\RestoreAccount;
use App\Modules\Ledger\Actions\SaveAccount;
use App\Modules\Ledger\Actions\SetMapping;
use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountOption;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\JournalAccountUsage;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Tenancy\MissingSchoolContext;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

it('a mapped account cannot be archived', function (): void {
    [$a] = twoSchools();
    ActsInSchool::accountant($a);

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
    ActsInSchool::accountant($a);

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
    ActsInSchool::accountant($a);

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
    ActsInSchool::accountant($a);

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
    ActsInSchool::none();
    expect(fn () => app(AddBankAccount::class)->handle('BoB current'))->toThrow(MissingSchoolContext::class);
});

it('re-reads and locks the account before archiving or restoring it', function (): void {
    [$a] = twoSchools();
    ActsInSchool::accountant($a);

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
    ActsInSchool::accountant($a);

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
    ActsInSchool::accountant($a);

    inSchool($a, function (): void {
        app(ApplyChartTemplate::class)->handle();
        $chart = app(ChartAccounts::class);

        $equity = $chart->postable(AccountFilter::type(AccountType::Equity));
        expect(array_map(fn (AccountOption $option): string => $option->code.' '.$option->name, $equity))->toBe(["3000 Owner's capital", '3100 Accumulated surplus', '3900 Opening balance equity'])
            ->and($equity[0]->id)->toBe(LedgerChart::account('3000')->id)
            ->and($chart->idForMapping('fees.receivable'))->toBe(LedgerChart::account('1200')->id)
            ->and($chart->idForMapping('payroll.net_pay_payable'))->toBeNull()
            ->and($chart->idForSystemKey('fees.concessions'))->toBe(LedgerChart::account('4100')->id)
            ->and($chart->isPostable(LedgerChart::account('1200')->id))->toBeTrue()
            ->and($chart->isPostable(LedgerChart::account('1200')->id, AccountFilter::type(AccountType::Asset)))->toBeTrue()
            ->and($chart->isPostable(LedgerChart::account('1200')->id, AccountFilter::type(AccountType::Liability)))->toBeFalse()
            ->and($chart->isPostable(LedgerChart::account('1000')->id))->toBeFalse()
            ->and($chart->isPostable(LedgerChart::account('2310')->id))->toBeFalse()
            ->and($chart->isPostable('not-a-uuid'))->toBeFalse();

        app(ArchiveAccount::class)->handle(LedgerChart::account('1300'));
        expect($chart->isPostable(LedgerChart::account('1300')->id))->toBeFalse()
            ->and(array_map(fn (AccountOption $option): string => $option->code, $chart->postable(AccountFilter::type(AccountType::Asset))))->not->toContain('1300');
    });
});

it('keeps one school\'s chart from another', function (): void {
    [$a, $b] = twoSchools();

    $receivableOfA = inSchool($a, function (): string {
        app(ApplyChartTemplate::class)->handle();

        return LedgerChart::account('1200')->id;
    });

    ActsInSchool::accountant($b);
    inSchool($b, function () use ($receivableOfA): void {
        $chart = app(ChartAccounts::class);

        expect(LedgerAccount::query()->count())->toBe(0)
            ->and($chart->idForMapping('fees.receivable'))->toBeNull()
            ->and($chart->isPostable($receivableOfA))->toBeFalse()
            ->and($chart->postable(AccountFilter::type(AccountType::Asset)))->toBe([]);

        // B's own chart is applied on its own, with the same codes, and answers with its own accounts.
        app(ApplyChartTemplate::class)->handle();
        expect(LedgerChart::account('1200')->id)->not->toBe($receivableOfA)
            ->and($chart->idForMapping('fees.receivable'))->toBe(LedgerChart::account('1200')->id)
            ->and($chart->isPostable($receivableOfA))->toBeFalse()
            ->and(app(AddBankAccount::class)->handle('BoB current')->code)->toBe('1110');
    });

    inSchool($a, fn () => expect(LedgerAccount::query()->count())->toBe(64));
});

/**
 * $school's books as booksOf() leaves them (the standard chart, 2027's months, switched over on 1 January 2027), with
 * its accountant signed in: SaveAccount and SetMapping need ledger.setup.manage.
 *
 * @return array{FiscalPeriod, FiscalPeriod}
 */
function chartWithAccountant(School $school): array
{
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $months = booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return $months;
}

/** Saves $account (null: a new one) with SaveAccount, each argument the account's own unless given. */
function saveAccount(?LedgerAccount $account, ?string $code = null, ?string $name = null, ?AccountType $type = null, string|false|null $parent = false, ?bool $postable = null, CashFlowActivity|false|null $activity = false): LedgerAccount
{
    return app(SaveAccount::class)->handle(
        $account,
        $code ?? $account->code ?? '',
        $name ?? $account->name ?? '',
        $type ?? $account->type ?? AccountType::Expense,
        $parent === false ? $account?->parent_id : $parent,
        $postable ?? $account->is_postable ?? true,
        $activity === false ? $account?->cash_flow_activity : $activity,
    );
}

it('adds, renames, archives and restores an account', function (): void {
    [$a] = twoSchools();
    chartWithAccountant($a);
    $premises = LedgerChart::account('5200');

    // A new postable expense under Premises; its name trimmed.
    $garden = saveAccount(null, '5250', ' Garden ', AccountType::Expense, $premises->id, true, CashFlowActivity::Operating);
    expect([$garden->code, $garden->name, $garden->type, $garden->parent_id, $garden->is_postable, $garden->cash_flow_activity])
        ->toBe(['5250', 'Garden', AccountType::Expense, $premises->id, true, CashFlowActivity::Operating])
        ->and(app(ChartAccounts::class)->isPostable($garden->id, AccountFilter::type(AccountType::Expense)))->toBeTrue();

    // Renamed, and given another code, while nothing is posted to it.
    $renamed = saveAccount($garden, code: '5260', name: 'Garden and grounds');
    expect(LedgerChart::account('5260')->name)->toBe('Garden and grounds')
        ->and($renamed->id)->toBe($garden->id)
        ->and(AuditEvent::query()->where('subject_id', $garden->id)->pluck('action')->all())->toContain('ledger.account.created', 'ledger.account.updated');

    // A group of its own at the top, and an account under it.
    $events = saveAccount(null, '5700', 'Events', AccountType::Expense, null, false, CashFlowActivity::Operating);
    $sports = saveAccount(null, '5710', 'Sports day', AccountType::Expense, $events->id, true, CashFlowActivity::Operating);
    expect(app(ChartAccounts::class)->isPostable($events->id))->toBeFalse()
        ->and($sports->parent_id)->toBe($events->id);

    // What is typed is checked: four digits, a code not taken, a name.
    expect(refusedWith(fn () => saveAccount(null, '57a0', 'Bad', AccountType::Expense, null, true, null)))->toBe('code|ledger.account.code_invalid')
        ->and(refusedWith(fn () => saveAccount(null, '571', 'Bad', AccountType::Expense, null, true, null)))->toBe('code|ledger.account.code_invalid')
        ->and(refusedWith(fn () => saveAccount(null, '5260', 'Twice', AccountType::Expense, null, true, null)))->toBe('code|ledger.account.code_taken')
        ->and(refusedWith(fn () => saveAccount($sports, code: '5700')))->toBe('code|ledger.account.code_taken')
        ->and(refusedWith(fn () => saveAccount(null, '5720', '  ', AccountType::Expense, null, true, null)))->toBe('name|ledger.account.name_required');

    // The parent is a live group of the same type, and never the account itself or one under it.
    $subgroup = saveAccount(null, '5750', 'Prize giving', AccountType::Expense, $events->id, false, null);
    expect(refusedWith(fn () => saveAccount(null, '5720', 'Bad', AccountType::Expense, LedgerChart::account('5210')->id, true, null)))->toBe('parent|ledger.account.parent_invalid')
        ->and(refusedWith(fn () => saveAccount(null, '5720', 'Bad', AccountType::Expense, LedgerChart::account('4200')->id, true, null)))->toBe('parent|ledger.account.parent_invalid')
        ->and(refusedWith(fn () => saveAccount(null, '5720', 'Bad', AccountType::Expense, 'not-a-uuid', true, null)))->toBe('parent|ledger.account.parent_invalid')
        ->and(refusedWith(fn () => saveAccount($events, parent: $events->id)))->toBe('parent|ledger.account.parent_invalid')
        ->and(refusedWith(fn () => saveAccount($events, parent: $subgroup->id)))->toBe('parent|ledger.account.parent_invalid');

    // A group with accounts under it stays a group of its type: they would sit under a postable account, or one of
    // another type.
    expect(refusedWith(fn () => saveAccount($events, postable: true)))->toBe('is_postable|ledger.account.has_children')
        ->and(refusedWith(fn () => saveAccount($events, type: AccountType::Income)))->toBe('type|ledger.account.has_children');

    // Archived (ArchiveAccount, as the chart's row action calls it), it is not edited until it is restored.
    app(ArchiveAccount::class)->handle($sports);
    expect(LedgerChart::account('5710')->archived_at)->not->toBeNull()
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('5710'), name: 'Sports week')))->toBe('account|ledger.account.archived')
        ->and(refusedWith(fn () => saveAccount(null, '5720', 'Bad', AccountType::Expense, LedgerChart::account('5710')->id, true, null)))->toBe('parent|ledger.account.parent_invalid');
    app(RestoreAccount::class)->handle(LedgerChart::account('5710'));
    expect(saveAccount(LedgerChart::account('5710'), name: 'Sports week')->name)->toBe('Sports week');

    // An archived group takes no new account.
    app(ArchiveAccount::class)->handle($subgroup);
    expect(refusedWith(fn () => saveAccount(null, '5760', 'Bad', AccountType::Expense, $subgroup->id, true, null)))->toBe('parent|ledger.account.parent_invalid');
});

it('a group account cannot be posted to', function (): void {
    [$a] = twoSchools();
    [$january] = chartWithAccountant($a);
    saveAccount(null, '5700', 'Events', AccountType::Expense, null, false, CashFlowActivity::Operating);

    // Not offered to any picker, and refused by the database for any writer (sms_app, the default connection).
    expect(app(ChartAccounts::class)->isPostable(LedgerChart::account('5700')->id))->toBeFalse()
        ->and(array_map(fn (AccountOption $option): string => $option->code, app(ChartAccounts::class)->postable(AccountFilter::type(AccountType::Expense))))->not->toContain('5700');
    expectViolation(fn () => Postings::handWritten($january, [['5700', 100, 0], ['1010', 0, 100]]), 'journal_lines_account_postable');
    expect(JournalLine::query()->count())->toBe(0);
});

it('a new account cannot be made a control or money account', function (): void {
    [$a] = twoSchools();
    chartWithAccountant($a);

    // Under Cash and bank, beside the money accounts, it is still a plain account: banks come from AddBankAccount.
    $float = saveAccount(null, '1030', 'Cash in transit', AccountType::Asset, LedgerChart::account('1000')->id, true, null);
    expect([$float->is_control, $float->party_kind, $float->system_key, $float->money_kind])->toBe([false, null, null, null])
        ->and(LedgerChart::account('1030')->money_kind)->toBeNull();

    // A control or money account is renamed, and keeps what makes it one.
    $receivable = saveAccount(LedgerChart::account('1200'), name: 'Student fees receivable');
    $bank = saveAccount(LedgerChart::account('1100'), name: 'Bank of Bhutan');
    expect([$receivable->name, $receivable->is_control, $receivable->party_kind])->toBe(['Student fees receivable', true, PartyKind::Student])
        ->and([$bank->name, $bank->money_kind, $bank->cash_flow_activity])->toBe(['Bank of Bhutan', MoneyKind::Bank, null])
        ->and(LedgerChart::account('4010')->system_key)->toBe(saveAccount(LedgerChart::account('4010'), name: 'Tuition')->system_key);

    // But neither changes its type or becomes a group; a money account takes no cash flow activity.
    expect(refusedWith(fn () => saveAccount(LedgerChart::account('1100'), postable: false)))->toBe('type|ledger.account.kind_fixed')
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('1010'), type: AccountType::Expense)))->toBe('type|ledger.account.kind_fixed')
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('2000'), type: AccountType::Asset)))->toBe('type|ledger.account.kind_fixed')
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('4010'), type: AccountType::Expense)))->toBe('type|ledger.account.kind_fixed')
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('1100'), activity: CashFlowActivity::Operating)))->toBe('activity|ledger.account.money_no_activity')
        ->and(LedgerChart::account('1100')->is_postable)->toBeTrue()
        ->and(LedgerChart::account('2000')->type)->toBe(AccountType::Liability);
});

it('an account with lines keeps its type and postability', function (): void {
    [$a] = twoSchools();
    chartWithAccountant($a);
    Postings::post(Postings::request([Postings::line('1400', Side::Debit, 5000), Postings::line('4290', Side::Credit, 5000)]));
    $other = LedgerChart::account('1400');

    // Its name and its cash flow activity change.
    $saved = saveAccount($other, name: 'Sundry receivables', activity: CashFlowActivity::Investing);
    expect([$saved->name, $saved->cash_flow_activity])->toBe(['Sundry receivables', CashFlowActivity::Investing]);

    // Nothing else: refused by the Action before the database's own guard (ledger_accounts_posted) sees it.
    expect(refusedWith(fn () => saveAccount(LedgerChart::account('1400'), type: AccountType::Liability)))->toBe('type|ledger.account.kind_fixed')
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('1400'), postable: false)))->toBe('type|ledger.account.kind_fixed')
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('1400'), code: '1410')))->toBe('type|ledger.account.kind_fixed')
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('1400'), parent: LedgerChart::account('1500')->id)))->toBe('type|ledger.account.kind_fixed')
        ->and(LedgerChart::account('1400')->type)->toBe(AccountType::Asset);

    // Without lines, mapping or module using it, an account changes type: 1300 becomes a liability.
    expect(saveAccount(LedgerChart::account('1300'), type: AccountType::Liability)->type)->toBe(AccountType::Liability)
        // A mapped account keeps its type and postability even before anything is posted to it.
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('2200'), type: AccountType::Expense)))->toBe('type|ledger.account.kind_fixed')
        ->and(refusedWith(fn () => saveAccount(LedgerChart::account('5460'), postable: false)))->toBe('type|ledger.account.kind_fixed')
        // A mapped account without lines may still be renumbered or moved (only lines fix those).
        ->and(saveAccount(LedgerChart::account('2200'), code: '2210')->code)->toBe('2210');
});

it('a mapping points only at an account of the right type, and not once it has lines', function (): void {
    [$a] = twoSchools();
    chartWithAccountant($a);
    $set = app(SetMapping::class);

    // Only a key the template declares.
    expect(refusedWith(fn () => $set->handle('payroll.net_pay_payable', LedgerChart::account('2300')->id)))->toBe('mapping|ledger.mapping.unknown');

    // Bank charges to Sundry expenses: an expense with no party, as the template's 5460.
    $mapping = $set->handle('banking.charges', LedgerChart::account('5490')->id);
    expect($mapping->account_id)->toBe(LedgerChart::account('5490')->id)
        ->and(app(ChartAccounts::class)->idForMapping('banking.charges'))->toBe(LedgerChart::account('5490')->id)
        ->and(AuditEvent::query()->where('subject_id', $mapping->id)->pluck('action')->all())->toContain('ledger.account_mapping.updated');

    // 5460 is no longer mapped, so it may be archived; an archived account is never mapped.
    app(ArchiveAccount::class)->handle(LedgerChart::account('5460'));
    $invalid = fn (string $key, string $accountId): ?string => refusedWith(fn () => $set->handle($key, $accountId));
    expect($invalid('banking.charges', LedgerChart::account('5460')->id))->toBe('account|ledger.mapping.account_invalid')
        // Of another type, a group, no account at all, or without the template's party kind.
        ->and($invalid('banking.charges', LedgerChart::account('4290')->id))->toBe('account|ledger.mapping.account_invalid')
        ->and($invalid('banking.charges', LedgerChart::account('5400')->id))->toBe('account|ledger.mapping.account_invalid')
        ->and($invalid('banking.charges', 'not-a-uuid'))->toBe('account|ledger.mapping.account_invalid')
        ->and($invalid('fees.receivable', LedgerChart::account('1400')->id))->toBe('account|ledger.mapping.account_invalid')
        ->and($invalid('payables.tax_withheld', LedgerChart::account('2000')->id))->toBe('account|ledger.mapping.account_invalid')
        // Another account a module finds by its system key is never mapped: not 3100 Accumulated surplus as the
        // opening balances' equity, nor a fee head's income account as bank interest.
        ->and($invalid('ledger.opening_equity', LedgerChart::account('3100')->id))->toBe('account|ledger.mapping.account_invalid')
        ->and($invalid('banking.interest', LedgerChart::account('4010')->id))->toBe('account|ledger.mapping.account_invalid')
        ->and(app(ChartAccounts::class)->idForMapping('ledger.opening_equity'))->toBe(LedgerChart::account('3900')->id)
        ->and(app(ChartAccounts::class)->idForMapping('banking.charges'))->toBe(LedgerChart::account('5490')->id);

    // Posted to through the mapping, it stays: a mapping whose account has lines is not changed.
    Postings::post(Postings::request([Postings::line('banking.charges', Side::Debit, 300), Postings::line('1010', Side::Credit, 300)]));
    app(RestoreAccount::class)->handle(LedgerChart::account('5460'));
    expect($invalid('banking.charges', LedgerChart::account('5460')->id))->toBe('account|ledger.mapping.in_use')
        ->and(app(ChartAccounts::class)->idForMapping('banking.charges'))->toBe(LedgerChart::account('5490')->id);

    // The two accounts are locked in id order, whichever is the current one, so two re-mappings that swap accounts
    // between keys cannot deadlock.
    $locked = function (Closure $change): array {
        $ids = [];
        DB::listen(function (QueryExecuted $query) use (&$ids): void {
            if (str_contains($query->sql, '"ledger_accounts"') && (str_contains($query->sql, 'for update') || str_contains($query->sql, 'for share'))) {
                $ids[] = $query->bindings[0] ?? null;
            }
        });
        $change();

        return $ids;
    };
    [$low, $high] = collect([LedgerChart::account('5240')->id, LedgerChart::account('5230')->id])->sort()->values()->all();
    $set->handle('fees.bad_debts', $high);
    expect($locked(fn () => $set->handle('fees.bad_debts', $low)))->toBe([$low, $high])
        ->and($locked(fn () => $set->handle('fees.bad_debts', $high)))->toBe([$low, $high]);

    // Setting it to the account it has already changes nothing.
    expect($set->handle('banking.charges', LedgerChart::account('5490')->id)->account_id)->toBe(LedgerChart::account('5490')->id);
});

it('asks for ledger.setup.manage in every chart Action, not only in the screens (phase L review I7)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Accountant));
    app(ApplyChartTemplate::class)->handle();
    app(ArchiveAccount::class)->handle(LedgerChart::account('1300'));

    // The principal sees the books but keeps no chart.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    foreach ([
        'archive' => fn () => app(ArchiveAccount::class)->handle(LedgerChart::account('5310')),
        'restore' => fn () => app(RestoreAccount::class)->handle(LedgerChart::account('1300')),
        'add a bank' => fn () => app(AddBankAccount::class)->handle('Second bank'),
        'name a money account' => fn () => app(NameMoneyAccount::class)->handle(LedgerChart::account('1100'), 'Bank of Bhutan'),
    ] as $what => $call) {
        expect($call)->toThrow(AuthorizationException::class, null, $what);
    }
    expect(LedgerChart::account('5310')->archived_at)->toBeNull()
        ->and(LedgerChart::account('1300')->archived_at)->not->toBeNull()
        ->and(LedgerChart::account('1100')->name)->not->toBe('Bank of Bhutan')
        ->and(LedgerAccount::query()->where('name', 'Second bank')->exists())->toBeFalse();
});
