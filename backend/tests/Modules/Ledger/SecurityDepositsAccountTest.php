<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Actions\SetMapping;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Livewire\Mappings;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\SecurityDepositsAccount;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\PendingCommand;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\ManualJournals;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Postings;

/*
 * Account 2400 is the students' security deposits (pilot plan B2.1, N6, R24, R46): a student control account with
 * the mapping fees.deposit, and fees.deposit_kept on an income account of its own, 4295 "Deposits kept for damages".
 * New schools get both from the template; an existing school is converted while its 2400 has no lines, and one whose
 * 2400 has lines gets an account of its own through ledger:security-deposits.
 */

beforeEach(function (): void {
    // feesBooksOf() switches over on 1 November 2026, which must not be after today.
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * $school with Books setup done and its chart as the standard template stood before B2.1: 2400 "Refundable deposits
 * held", a plain liability, no 4295 and neither deposit mapping. Its accountant is signed in.
 */
function sdOldBooks(School $school): void
{
    feesBooksOf($school);
    AccountMapping::query()->whereIn('mapping_key', [SecurityDepositsAccount::HELD, SecurityDepositsAccount::KEPT])->get()->each(fn (AccountMapping $mapping) => $mapping->delete());
    LedgerChart::account('4295')->delete();
    LedgerChart::account('2400')->forceFill(['name' => 'Refundable deposits held', 'is_control' => false, 'party_kind' => null])->save();
}

/** The code of the account $key points at in the current school, or null. */
function sdMapped(string $key): ?string
{
    return AccountMapping::query()->where('mapping_key', $key)->with('account')->first()?->account->code;
}

/** `ledger:security-deposits` for $school, typed. */
function sdCommand(School $school): PendingCommand
{
    $pending = http()->artisan('ledger:security-deposits', ['--school' => $school->slug]);

    return $pending instanceof PendingCommand ? $pending : throw new LogicException('The command ran without being mocked.');
}

/** What convert() answers in the current school. */
function sdConvert(): ?string
{
    return app(SecurityDepositsAccount::class)->convert();
}

/**
 * Every account and mapping of the current school, as plain rows, to see that nothing changed.
 *
 * @return array{accounts: array<int, array<string, mixed>>, mappings: array<mixed>}
 */
function sdChart(): array
{
    return [
        'accounts' => LedgerAccount::query()->orderBy('code')->get()->map(fn (LedgerAccount $account): array => [...$account->only(['code', 'name', 'type', 'parent_id', 'is_postable', 'is_control', 'party_kind', 'system_key']), 'archived_at' => $account->archived_at?->toIso8601String()])->all(),
        'mappings' => AccountMapping::query()->orderBy('mapping_key')->pluck('account_id', 'mapping_key')->all(),
    ];
}

/**
 * What convert() answers once the current school's old 2400 takes $change, checking it changed nothing; the account is
 * then put back as it was unless $restore is false.
 *
 * @param  array<string, mixed>  $change
 */
function sdLeftAloneBy(array $change, bool $restore = true): string
{
    $held = fn (): LedgerAccount => LedgerAccount::query()->where('name', 'Refundable deposits held')->sole();
    $held()->forceFill($change)->save();
    $before = sdChart();
    $answer = sdConvert() ?? 'converted';
    expect(sdChart())->toBe($before);
    if ($restore) {
        $held()->forceFill(['code' => '2400', 'type' => AccountType::Liability, 'is_postable' => true, 'is_control' => false, 'party_kind' => null, 'archived_at' => null])->save();
    }

    return $answer;
}

it('gives a new school 2400 "Security deposits held" as a student control account, fees.deposit on it, and fees.deposit_kept on a new income account 4295 "Deposits kept for damages"', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    $held = LedgerChart::account('2400');
    $kept = LedgerChart::account('4295');
    expect([$held->name, $held->type, $held->is_postable, $held->is_control, $held->party_kind, $held->system_key, $held->cash_flow_activity])
        ->toBe(['Security deposits held', AccountType::Liability, true, true, PartyKind::Student, null, CashFlowActivity::Operating])
        ->and([$kept->name, $kept->type, $kept->parent_id, $kept->is_postable, $kept->is_control, $kept->party_kind, $kept->system_key, $kept->cash_flow_activity])
        ->toBe(['Deposits kept for damages', AccountType::Income, LedgerChart::account('4200')->id, true, false, null, null, CashFlowActivity::Operating])
        ->and(sdMapped('fees.deposit'))->toBe('2400')
        ->and(sdMapped('fees.deposit_kept'))->toBe('4295')
        // The template and SetMapping agree on what each key may point at.
        ->and(SetMapping::keys()['fees.deposit'])->toBe([AccountType::Liability, PartyKind::Student, null])
        ->and(SetMapping::keys()['fees.deposit_kept'])->toBe([AccountType::Income, null, null]);

    // A school made from the new template is already done: nothing to convert, nothing changes.
    $before = sdChart();
    expect(sdConvert())->toBeNull()
        ->and(sdChart())->toBe($before);
});

it('converts an existing school whose 2400 has no journal lines, and audits the account change, the new account and the two mappings', function (): void {
    [$a] = twoSchools();
    sdOldBooks($a);
    $seen = AuditEvent::query()->pluck('id')->all();

    expect(sdConvert())->toBeNull();

    $held = LedgerChart::account('2400');
    $kept = LedgerChart::account('4295');
    expect([$held->name, $held->is_control, $held->party_kind, $held->type, $held->is_postable])->toBe(['Security deposits held', true, PartyKind::Student, AccountType::Liability, true])
        ->and([$kept->name, $kept->type, $kept->parent_id, $kept->is_postable, $kept->cash_flow_activity])->toBe(['Deposits kept for damages', AccountType::Income, LedgerChart::account('4200')->id, true, CashFlowActivity::Operating])
        ->and(sdMapped('fees.deposit'))->toBe('2400')
        ->and(sdMapped('fees.deposit_kept'))->toBe('4295');

    $mappings = AccountMapping::query()->whereIn('mapping_key', ['fees.deposit', 'fees.deposit_kept'])->pluck('id')->all();
    $events = AuditEvent::query()->whereNotIn('id', $seen)->get();
    $actions = fn (string|array $subjects): array => $events->whereIn('subject_id', (array) $subjects)->pluck('action')->values()->all();
    expect($actions($held->id))->toBe(['ledger.account.updated'])
        ->and($actions($kept->id))->toBe(['ledger.account.created'])
        ->and($actions($mappings))->toBe(['ledger.account_mapping.created', 'ledger.account_mapping.created'])
        ->and($events)->toHaveCount(4);
});

it('keeps the name of a 2400 the school renamed', function (): void {
    [$a] = twoSchools();
    sdOldBooks($a);
    LedgerChart::account('2400')->forceFill(['name' => 'Caution money'])->save();

    expect(sdConvert())->toBeNull();
    $held = LedgerChart::account('2400');
    expect([$held->name, $held->is_control, $held->party_kind])->toBe(['Caution money', true, PartyKind::Student]);
});

it('leaves alone, and reports has_lines for, a school whose 2400 carries an opening figure posted or any other line', function (): void {
    [$a, $b] = twoSchools();

    // An opening figure, posted with the opening journal.
    sdOldBooks($a);
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 500_000), Postings::line('2400', Side::Credit, 500_000)], '2026-11-01', kind: PostingKind::Opening));
    $before = sdChart();
    expect(sdConvert())->toBe(SecurityDepositsAccount::HAS_LINES)
        ->and(sdChart())->toBe($before)
        ->and(sdMapped('fees.deposit'))->toBeNull()
        ->and(sdMapped('fees.deposit_kept'))->toBeNull();

    // Any other line.
    sdOldBooks($b);
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 20_000), Postings::line('2400', Side::Credit, 20_000)], '2026-11-10'));
    $before = sdChart();
    expect(sdConvert())->toBe(SecurityDepositsAccount::HAS_LINES)
        ->and(sdChart())->toBe($before);
});

it('leaves alone a school with no chart, with no account coded 2400, or whose 2400 is archived, a group or not a liability', function (): void {
    [$a, $b] = twoSchools();

    // No chart at all.
    ActsInSchool::as($a);
    expect(sdConvert())->toBe(SecurityDepositsAccount::NO_CHART)
        ->and(LedgerAccount::query()->count())->toBe(0);
    ActsInSchool::none();

    sdOldBooks($b);
    expect(sdLeftAloneBy(['code' => '2401']))->toBe(SecurityDepositsAccount::NO_2400)
        ->and(sdLeftAloneBy(['archived_at' => now()]))->toBe(SecurityDepositsAccount::NOT_A_PLAIN_LIABILITY)
        ->and(sdLeftAloneBy(['is_postable' => false]))->toBe(SecurityDepositsAccount::NOT_A_PLAIN_LIABILITY)
        ->and(sdLeftAloneBy(['type' => AccountType::Asset]))->toBe(SecurityDepositsAccount::NOT_A_PLAIN_LIABILITY)
        ->and(sdLeftAloneBy(['is_control' => true, 'party_kind' => PartyKind::Supplier]))->toBe(SecurityDepositsAccount::NOT_A_PLAIN_LIABILITY)
        // Last: a system key, once set, stays (ledger_accounts_system_key).
        ->and(sdLeftAloneBy(['system_key' => 'school.own_key'], restore: false))->toBe(SecurityDepositsAccount::NOT_A_PLAIN_LIABILITY)
        ->and(sdMapped('fees.deposit'))->toBeNull()
        ->and(sdMapped('fees.deposit_kept'))->toBeNull();
});

it('adds 4295 to an existing school and maps fees.deposit_kept to it; takes 4296 where 4295 is used; adds none, and says so, where the school has no 4200 group', function (): void {
    [$a, $b] = twoSchools();
    $c = School::factory()->create();

    sdOldBooks($a);
    expect(sdConvert())->toBeNull()
        ->and(sdMapped('fees.deposit_kept'))->toBe('4295');
    ActsInSchool::none();

    // 4295 taken (here by an archived account: a code is taken archived or not), so the next free code.
    sdOldBooks($b);
    LedgerAccount::factory()->create(['code' => '4295', 'name' => 'Old sundry', 'type' => AccountType::Income, 'is_postable' => true, 'archived_at' => now()]);
    expect(sdConvert())->toBeNull()
        ->and(sdMapped('fees.deposit_kept'))->toBe('4296')
        ->and(LedgerChart::account('4296')->name)->toBe('Deposits kept for damages');
    ActsInSchool::none();

    // No 4200 group: 2400 is still converted, no kept account is added, and the log says so.
    sdOldBooks($c);
    LedgerChart::account('4200')->forceFill(['code' => '4199'])->save();
    $accounts = LedgerAccount::query()->count();
    $log = Log::spy();
    expect(sdConvert())->toBeNull()
        ->and(sdMapped('fees.deposit'))->toBe('2400')
        ->and(sdMapped('fees.deposit_kept'))->toBeNull()
        ->and(LedgerAccount::query()->count())->toBe($accounts);
    $log->shouldHaveReceived('warning')->with('ledger.security_deposits.no_kept_account', Mockery::on(fn (array $context): bool => $context['school'] === $c->slug && $context['reason'] === 'no_4200_group'));
});

it('lets the accountant move fees.deposit_kept on the Mappings screen while its account has no lines', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    app(SetMapping::class)->handle('fees.deposit_kept', LedgerChart::account('4290')->id);
    expect(sdMapped('fees.deposit_kept'))->toBe('4290');
    app(SetMapping::class)->handle('fees.deposit_kept', LedgerChart::account('4295')->id);
    expect(sdMapped('fees.deposit_kept'))->toBe('4295');

    // Once a line is on it, the mapping is fixed.
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 1_000), Postings::line('fees.deposit_kept', Side::Credit, 1_000)], '2026-11-10'));
    expect(refusedWith(fn () => app(SetMapping::class)->handle('fees.deposit_kept', LedgerChart::account('4290')->id)))->toBe('account|ledger.mapping.in_use');
});

it('changes nothing when run a second time', function (): void {
    [$a, $b] = twoSchools();

    sdOldBooks($a);
    expect(sdConvert())->toBeNull();
    $before = sdChart();
    $events = AuditEvent::query()->count();
    expect(sdConvert())->toBeNull()
        ->and(sdChart())->toBe($before)
        ->and(AuditEvent::query()->count())->toBe($events);
    ActsInSchool::none();

    // The command, twice, on a school whose 2400 has lines: one account of its own, not two.
    sdOldBooks($b);
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 20_000), Postings::line('2400', Side::Credit, 20_000)], '2026-11-10'));
    ActsInSchool::none();
    sdCommand($b)->assertExitCode(0);
    $before = inSchool($b, fn (): array => sdChart());
    sdCommand($b)
        ->expectsOutputToContain(__('ledger.security_deposits.done', ['school' => $b->slug, 'account' => '2410 Security deposits held']))
        ->assertExitCode(0);
    expect(inSchool($b, fn (): array => sdChart()))->toBe($before);
});

it('gives a school whose 2400 has lines its own account 2410 through ledger:security-deposits, maps fees.deposit to it, and leaves 2400 as it was', function (): void {
    [$a] = twoSchools();
    sdOldBooks($a);
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 20_000), Postings::line('2400', Side::Credit, 20_000)], '2026-11-10'));
    $old = LedgerChart::account('2400')->only(['name', 'type', 'is_postable', 'is_control', 'party_kind', 'system_key', 'archived_at']);
    ActsInSchool::none();

    sdCommand($a)
        ->expectsOutputToContain(__('ledger.security_deposits.separate', ['school' => $a->slug, 'account' => '2410 Security deposits held']))
        ->assertExitCode(0);

    inSchool($a, function () use ($old): void {
        $own = LedgerChart::account('2410');
        expect([$own->name, $own->type, $own->parent_id, $own->is_postable, $own->is_control, $own->party_kind, $own->system_key, $own->cash_flow_activity])
            ->toBe(['Security deposits held', AccountType::Liability, null, true, true, PartyKind::Student, null, CashFlowActivity::Operating])
            ->and(sdMapped('fees.deposit'))->toBe('2410')
            ->and(sdMapped('fees.deposit_kept'))->toBe('4295')
            ->and(LedgerChart::account('2400')->only(array_keys($old)))->toBe($old)
            ->and(dbStrings("select sum(l.credit_amount - l.debit_amount)::text from journal_lines l join ledger_accounts a on a.id = l.account_id where a.code = '2400'"))->toBe(['20000']);
    });

    // A school with no lines on 2400 is simply converted by the command.
    $b = School::factory()->create();
    sdOldBooks($b);
    ActsInSchool::none();
    sdCommand($b)
        ->expectsOutputToContain(__('ledger.security_deposits.done', ['school' => $b->slug, 'account' => '2400 Security deposits held']))
        ->assertExitCode(0);
    expect(inSchool($b, fn (): ?string => sdMapped('fees.deposit')))->toBe('2400')
        ->and(inSchool($b, fn (): int => LedgerAccount::query()->where('code', '2410')->count()))->toBe(0);
});

it('leaves alone a 2400 another mapping points at, and the command gives that school an account of its own', function (): void {
    [$a] = twoSchools();
    sdOldBooks($a);
    // Tax withheld re-pointed at 2400 before any line: converting it would make every bill with tax fail (review F1).
    AccountMapping::query()->where('mapping_key', 'payables.tax_withheld')->sole()->forceFill(['account_id' => LedgerChart::account('2400')->id])->save();
    $before = sdChart();

    expect(sdConvert())->toBe(SecurityDepositsAccount::MAPPED_ELSEWHERE)
        ->and(sdChart())->toBe($before);
    ActsInSchool::none();

    sdCommand($a)
        ->expectsOutputToContain(__('ledger.security_deposits.separate', ['school' => $a->slug, 'account' => '2410 Security deposits held']))
        ->assertExitCode(0);
    inSchool($a, function (): void {
        expect(sdMapped('fees.deposit'))->toBe('2410')
            ->and(sdMapped('payables.tax_withheld'))->toBe('2400')
            ->and(LedgerChart::account('2400')->is_control)->toBeFalse();
    });
});

it('does not take a fees.deposit that shares its account with another key as done, and the command says so', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    // Written past SetMapping (which refuses it): fees.advance on the deposits account.
    AccountMapping::query()->where('mapping_key', 'fees.advance')->sole()->forceFill(['account_id' => LedgerChart::account('2400')->id])->save();
    $before = sdChart();

    expect(sdConvert())->toBe(SecurityDepositsAccount::HELD_SHARED)
        ->and(sdChart())->toBe($before);
    ActsInSchool::none();

    sdCommand($a)
        ->expectsOutputToContain(__('ledger.security_deposits.left_alone', ['school' => $a->slug, 'reason' => SecurityDepositsAccount::HELD_SHARED]))
        ->assertExitCode(1);
    expect(inSchool($a, fn (): array => sdChart()))->toBe($before);
});

it('gives a school with no 2400, or a 2400 that is no plain liability, an account of its own through the command', function (): void {
    [$a, $b] = twoSchools();

    sdOldBooks($a);
    LedgerChart::account('2400')->forceFill(['code' => '2401'])->save();
    expect(sdConvert())->toBe(SecurityDepositsAccount::NO_2400);
    ActsInSchool::none();
    sdCommand($a)
        ->expectsOutputToContain(__('ledger.security_deposits.separate', ['school' => $a->slug, 'account' => '2410 Security deposits held']))
        ->assertExitCode(0);
    expect(inSchool($a, fn (): ?string => sdMapped('fees.deposit')))->toBe('2410');

    sdOldBooks($b);
    LedgerChart::account('2400')->forceFill(['archived_at' => now()])->save();
    expect(sdConvert())->toBe(SecurityDepositsAccount::NOT_A_PLAIN_LIABILITY);
    ActsInSchool::none();
    sdCommand($b)
        ->expectsOutputToContain(__('ledger.security_deposits.separate', ['school' => $b->slug, 'account' => '2410 Security deposits held']))
        ->assertExitCode(0);
    expect(inSchool($b, fn (): ?string => sdMapped('fees.deposit')))->toBe('2410');
});

it('converts a 2400 with an opening figure typed but not posted; the opening journal then leaves 2400 out and still balances (R81)', function (): void {
    [$a] = twoSchools();
    sdOldBooks($a);
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(5_000)],
        ['account_id' => LedgerChart::account('2400')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(5_000)],
    ]);

    expect(sdConvert())->toBeNull()
        ->and(LedgerChart::account('2400')->is_control)->toBeTrue();

    $journal = app(PostOpeningJournal::class)->handle();
    $lines = JournalLine::query()->where('journal_id', $journal->id)->with('account:id,code')->get();
    expect($lines->sum(fn (JournalLine $line): int => $line->debit_amount->chhetrum))->toBe($lines->sum(fn (JournalLine $line): int => $line->credit_amount->chhetrum))
        ->and($lines->map(fn (JournalLine $line): string => $line->account->code ?? '')->sort()->values()->all())->toBe(['1100', '3900'])
        // 2400 is only compared now, and the per-student deposits are still to come: the opening is not settled.
        ->and(OpeningReads::settled())->toBeFalse();
});

it('still answers has_lines after the lines on 2400 are reversed: a reversal adds lines', function (): void {
    [$a] = twoSchools();
    sdOldBooks($a);
    $journal = Postings::post(Postings::request([Postings::line('1010', Side::Debit, 20_000), Postings::line('2400', Side::Credit, 20_000)], '2026-11-10'));
    Postings::reverse($journal, '2026-11-11');

    expect(sdConvert())->toBe(SecurityDepositsAccount::HAS_LINES)
        ->and(LedgerChart::account('2400')->is_control)->toBeFalse();
});

it('runs the conversion in every school from its migration and logs each school it leaves alone', function (): void {
    [$a, $b] = twoSchools();
    sdOldBooks($a);
    ActsInSchool::none();
    sdOldBooks($b);
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 20_000), Postings::line('2400', Side::Credit, 20_000)], '2026-11-10'));
    ActsInSchool::none();

    $log = Log::spy();
    $up = [require base_path('app/Modules/Ledger/Database/Migrations/2027_01_11_000002_make_2400_the_students_security_deposits.php'), 'up'];
    if (! is_callable($up)) {
        throw new LogicException('The migration has no up().');
    }
    $up();

    expect(inSchool($a, fn (): ?string => sdMapped('fees.deposit')))->toBe('2400')
        ->and(inSchool($b, fn (): ?string => sdMapped('fees.deposit')))->toBeNull()
        ->and(inSchool($b, fn (): int => LedgerAccount::query()->where('code', 'like', '24%')->count()))->toBe(1);
    $log->shouldHaveReceived('warning')->with('ledger.security_deposits.left_alone', Mockery::on(fn (array $context): bool => $context['school'] === $b->slug && $context['reason'] === SecurityDepositsAccount::HAS_LINES));
    $log->shouldNotHaveReceived('warning', ['ledger.security_deposits.left_alone', Mockery::on(fn (array $context): bool => $context['school'] === $a->slug)]);
});

it('offers both keys on the Mappings screen, each only with accounts of its kind', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $codes = fn (mixed $options): array => is_array($options)
        ? array_map(fn (int|string $id): string => LedgerAccount::query()->findOrFail($id)->code, array_keys($options))
        : throw new LogicException('No options');

    $screen = Livewire::test(Mappings::class);
    $screen->assertSeeInOrder([__('ledger.mapping_key.fees.deposit'), '2400 Security deposits held', __('ledger.mapping_key.fees.deposit_kept'), '4295 Deposits kept for damages']);

    // A student liability with no system key that no other per-party key points at: 2100 Fees received in advance fits
    // by kind, but fees.advance holds it, so it is not offered (R79, the controller's C-6; ruling R85).
    $screen->call('change', 'fees.deposit')->assertSet('changing', 'fees.deposit');
    expect($codes($screen->viewData('options')))->toBe(['2400']);
    $screen->call('change', 'fees.advance')->assertSet('changing', 'fees.advance');
    expect($codes($screen->viewData('options')))->toBe(['2100']);

    // An income account with no system key: never a fee head's income account or the concessions account.
    $screen->call('change', 'fees.deposit_kept')->assertSet('changing', 'fees.deposit_kept');
    expect($codes($screen->viewData('options')))->toBe(['4210', '4220', '4290', '4295']);
});

it('never points two per-student mappings at one account: deposits onto the advance account, advance onto the deposits account', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $advance = LedgerChart::account('2100')->id;
    $held = LedgerChart::account('2400')->id;

    // Each would mix two per-student balances in one control account and break both ties (R79, C-6).
    expect(refusedWith(fn () => app(SetMapping::class)->handle('fees.deposit', $advance)))->toBe('account|ledger.mapping.account_shared')
        ->and(refusedWith(fn () => app(SetMapping::class)->handle('fees.advance', $held)))->toBe('account|ledger.mapping.account_shared')
        ->and(__('ledger.mapping.account_shared', ['key' => __('ledger.mapping_key.fees.advance')]))->toContain('Fees paid in advance')
        ->and(sdMapped('fees.deposit'))->toBe('2400')
        ->and(sdMapped('fees.advance'))->toBe('2100');

    // Saving a mapping unchanged still works, and so does a move onto an account no other per-student key holds.
    expect(app(SetMapping::class)->handle('fees.deposit', $held)->account_id)->toBe($held)
        ->and(app(SetMapping::class)->handle('fees.advance', $advance)->account_id)->toBe($advance);
    $spare = LedgerAccount::query()->create(['code' => '2410', 'name' => 'Security deposits, second account', 'type' => AccountType::Liability, 'is_postable' => true, 'is_control' => true, 'party_kind' => PartyKind::Student, 'cash_flow_activity' => CashFlowActivity::Operating]);
    expect(app(SetMapping::class)->handle('fees.deposit', $spare->id)->account_id)->toBe($spare->id)
        // Its old account free again, the advance may now go there.
        ->and(app(SetMapping::class)->handle('fees.advance', $held)->account_id)->toBe($held);

    // The screen says it on the account field.
    $screen = Livewire::test(Mappings::class)->call('change', 'fees.deposit')->set('account', $held);
    $screen->call('save');
    $screen->assertHasErrors('account');
    $screen->assertSee(__('ledger.mapping.account_shared', ['key' => __('ledger.mapping_key.fees.advance')]));
});

it('refuses deposits onto the advance account when that account already has lines, still as account_shared (B2.2a review F4)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    ChecksBooksAfterEach::leaveUnchecked('advance is posted with no payment behind it, to give its account lines');
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 1_000), Postings::line('2100', Side::Credit, 1_000, Student::factory()->create()->id)], '2026-11-10'));

    expect(refusedWith(fn () => app(SetMapping::class)->handle('fees.deposit', LedgerChart::account('2100')->id)))->toBe('account|ledger.mapping.account_shared')
        ->and(sdMapped('fees.deposit'))->toBe('2400');
});

it('never lets a manual journal post to 2400 without a student once it is a control account', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);

    expect(LedgerAccount::anyControl([LedgerChart::account('2400')->id]))->toBeTrue();

    // A draft line on 2400 with no student is refused at submit; with a student it waits for the principal.
    $draft = ManualJournals::draft([ManualJournals::line('1010', Side::Debit, 1_000), ManualJournals::line('2400', Side::Credit, 1_000)], '2026-11-10', override: 'Deposit carried from the old books');
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBe('form|ledger.manual.party_required');
    $draft = ManualJournals::draft([ManualJournals::line('1010', Side::Debit, 1_000), ManualJournals::line('2400', Side::Credit, 1_000, $pema)], '2026-11-10', override: 'Deposit carried from the old books', draft: $draft);
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBeNull();

    // And the database refuses a line on it with no student, whoever writes it.
    expect(fn () => Postings::post(Postings::request([Postings::line('1010', Side::Debit, 1_000), Postings::line('2400', Side::Credit, 1_000)], '2026-11-10')))
        ->toThrow(QueryException::class, 'journal_lines_party');
});

it('is the template that names the new rows', function (): void {
    $rows = collect(ApplyChartTemplate::template()['accounts'])->keyBy(fn (array $row): string => $row[0]);
    expect($rows['2400'])->toBe(['2400', 'Security deposits held', AccountType::Liability, null, true, PartyKind::Student, null, null, CashFlowActivity::Operating])
        ->and($rows['4295'])->toBe(['4295', 'Deposits kept for damages', AccountType::Income, '4200', true, null, null, null, CashFlowActivity::Operating])
        ->and(ApplyChartTemplate::template()['mappings'])->toMatchArray(['fees.deposit' => '2400', 'fees.deposit_kept' => '4295']);
});
