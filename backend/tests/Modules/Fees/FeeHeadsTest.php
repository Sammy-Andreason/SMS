<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ArchiveConcessionType;
use App\Modules\Fees\Actions\ArchiveFeeHead;
use App\Modules\Fees\Actions\RestoreConcessionType;
use App\Modules\Fees\Actions\RestoreFeeHead;
use App\Modules\Fees\Actions\SaveConcessionType;
use App\Modules\Fees\Actions\SaveFeeHead;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** $school's books set up and fees switched on from November 2026, so its heads are the template's. */
function feesStartedIn(School $school): void
{
    feesBooksOf($school);
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));
}

/**
 * A new head's fields, on 4060 and 4100 unless others are given.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function headData(array $data = []): array
{
    return [
        'code' => 'TRP', 'name' => 'Trip', 'basis' => 'ad_hoc', 'applies_to' => 'all',
        'income_account_id' => LedgerChart::account('4060')->id, 'concession_account_id' => LedgerChart::account('4100')->id,
        ...$data,
    ];
}

/**
 * How SaveFeeHead refuses a new head of headData($data), or null.
 *
 * @param  array<string, mixed>  $data
 */
function headRefusal(array $data): ?string
{
    return refusedWith(fn () => app(SaveFeeHead::class)->handle(headData($data)));
}

it('a head in use cannot be archived without restore', function (): void {
    [$a] = twoSchools();
    feesStartedIn($a);
    $development = FeeHead::query()->where('code', 'DEV')->sole();

    // Archiving hides it from what is offered (and so from what is generated) ...
    app(ArchiveFeeHead::class)->handle($development);
    expect($development->archived_at)->not->toBeNull()
        ->and(FeeHead::query()->live()->pluck('code')->all())->not->toContain('DEV')
        ->and(auditTextIn($a, $development->id)[1])->toStartWith('fees.head.archived ');

    // ... and restore brings it back, as it was.
    app(RestoreFeeHead::class)->handle($development);
    expect($development->fresh()?->archived_at)->toBeNull()
        ->and(FeeHead::query()->live()->pluck('code')->all())->toContain('DEV')
        ->and(auditTextIn($a, $development->id)[2])->toStartWith('fees.head.restored ');

    // The opening balance head is the system's (C15 posts through it): never archived, and its basis is fixed.
    $opening = FeeHead::query()->where('system_key', 'opening_balance')->sole();
    expect(refusedWith(fn () => app(ArchiveFeeHead::class)->handle($opening)))->toBe('head|fees.head.system')
        ->and($opening->fresh()?->archived_at)->toBeNull()
        ->and(refusedWith(fn () => app(SaveFeeHead::class)->handle(['basis' => 'plan'], $opening)))->toBe('basis|fees.head.system_fixed')
        ->and(refusedWith(fn () => app(SaveFeeHead::class)->handle(['applies_to' => 'selected'], $opening)))->toBe('applies_to|fees.head.system_fixed');

    // Its name may still change.
    app(SaveFeeHead::class)->handle(['name' => 'Arrears brought forward'], $opening);
    expect($opening->fresh()?->name)->toBe('Arrears brought forward');
});

it('refuses an income account that is not a postable income account', function (): void {
    [$a, $b] = twoSchools();
    feesStartedIn($b);
    $theirs = LedgerChart::account('4060')->id;
    ActsInSchool::none();
    feesStartedIn($a);
    $archived = LedgerAccount::factory()->create(['type' => AccountType::Income, 'archived_at' => now()]);

    foreach ([
        LedgerChart::account('1200')->id,   // an asset
        LedgerChart::account('4000')->id,   // the fee income group, not postable
        $archived->id,
        $theirs,                             // another school's account: unknown here
        'not-an-id',
        '',
    ] as $account) {
        expect(headRefusal(['income_account_id' => $account]))->toBe('income_account_id|fees.head.income_account_invalid')
            ->and(headRefusal(['concession_account_id' => $account]))->toBe('concession_account_id|fees.head.concession_account_invalid');
    }

    expect(headRefusal(['code' => '']))->toBe('code|fees.head.code_required')
        ->and(headRefusal(['code' => 'TUI']))->toBe('code|fees.head.code_taken')
        ->and(headRefusal(['code' => 'tui']))->toBe('code|fees.head.code_taken')
        ->and(headRefusal(['code' => 'TR P']))->toBe('code|fees.head.code_invalid')
        ->and(headRefusal(['code' => 'TRÉ']))->toBe('code|fees.head.code_invalid')
        ->and(headRefusal(['code' => 'TR_P']))->toBe('code|fees.head.code_invalid')
        ->and(headRefusal(['name' => ' ']))->toBe('name|fees.head.name_required')
        ->and(headRefusal(['basis' => 'weekly']))->toBe('basis|fees.head.basis_invalid')
        ->and(headRefusal(['applies_to' => 'some']))->toBe('applies_to|fees.head.applies_to_invalid')
        ->and(FeeHead::query()->count())->toBe(8);

    // A good one is added at the end of the list, its code in capitals (letters, digits and hyphens).
    $trip = app(SaveFeeHead::class)->handle(headData(['code' => 'trp-2']));
    expect([$trip->code, $trip->basis, $trip->applies_to, $trip->position, $trip->system_key])
        ->toBe(['TRP-2', FeeBasis::AdHoc, FeeAppliesTo::All, 9, null])
        ->and(auditTextIn($a, $trip->id)[0])->toStartWith('fees.head.created ');
});

it('reports a head\'s income account as used, so the ledger will not archive it', function (): void {
    [$a] = twoSchools();
    feesStartedIn($a);
    $sports = LedgerAccount::factory()->create(['type' => AccountType::Income]);
    $waivers = LedgerAccount::factory()->create(['type' => AccountType::Income]);
    $head = app(SaveFeeHead::class)->handle(headData(['income_account_id' => $sports->id, 'concession_account_id' => $waivers->id]));

    expect(refusedWith(fn () => app(ArchiveAccount::class)->handle($sports)))->toBe('account|ledger.account.in_use')
        ->and(refusedWith(fn () => app(ArchiveAccount::class)->handle($waivers)))->toBe('account|ledger.account.in_use');

    // An archived head still points at its accounts (a restore brings it back as it was), so they stay in use.
    app(ArchiveFeeHead::class)->handle($head);
    expect(refusedWith(fn () => app(ArchiveAccount::class)->handle($sports)))->toBe('account|ledger.account.in_use');

    // Pointed elsewhere, the head lets them go.
    app(SaveFeeHead::class)->handle(['income_account_id' => LedgerChart::account('4060')->id, 'concession_account_id' => LedgerChart::account('4100')->id], $head);
    app(ArchiveAccount::class)->handle($sports);
    app(ArchiveAccount::class)->handle($waivers);
    expect($sports->archived_at)->not->toBeNull()
        ->and($waivers->archived_at)->not->toBeNull();
});

it('keeps concession types unique by name, archives and restores them', function (): void {
    [$a] = twoSchools();
    feesStartedIn($a);

    expect(refusedWith(fn () => app(SaveConcessionType::class)->handle(['name' => 'Sibling'])))->toBe('name|fees.concession_type.name_taken')
        ->and(refusedWith(fn () => app(SaveConcessionType::class)->handle(['name' => ''])))->toBe('name|fees.concession_type.name_required');

    $merit = app(SaveConcessionType::class)->handle(['name' => 'Merit']);
    app(ArchiveConcessionType::class)->handle($merit);
    expect(FeeConcessionType::query()->live()->pluck('name')->all())->not->toContain('Merit');
    app(RestoreConcessionType::class)->handle($merit);
    expect(FeeConcessionType::query()->live()->pluck('name')->all())->toContain('Merit')
        ->and(array_map(fn (string $row): string => Str::before($row, ' '), auditTextIn($a, $merit->id)))
        ->toBe(['fees.concession_type.created', 'fees.concession_type.archived', 'fees.concession_type.restored']);
});

/*
 * A fee-head save and an archive of its account, on two real connections outside the test's wrapping transaction.
 * SaveFeeHead holds each account FOR SHARE (ChartAccounts::lockPostable) until it commits, and ArchiveAccount holds
 * the account FOR UPDATE before it asks FeesAccountUsage, so whichever starts first, the other waits and then sees
 * what it did.
 */

/**
 * The race school's two income accounts (no chart: nothing to unpick but these and the head).
 *
 * @return array{LedgerAccount, LedgerAccount}
 */
function racedHeadAccounts(School $school): array
{
    ActsInSchool::as($school);
    // An accountant signed in, as FeeRace's (SaveFeeHead checks fees.setup.manage itself, phase C review M9);
    // purgeRacedHeads() deletes the user again.
    $user = User::factory()->create();
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Accountant], null, [], null, app(PermissionRegistry::class)));

    return [LedgerAccount::factory()->create(['type' => AccountType::Income]), LedgerAccount::factory()->create(['type' => AccountType::Income])];
}

function purgeRacedHeads(?School $school): void
{
    $userId = Auth::id();
    app()->forgetInstance(AccessContext::class);
    RaceConnection::close(null, fn () => null);

    if ($school instanceof School) {
        ActsInSchool::purgeAudit($school);
        ActsInSchool::purgeFacts($school, ['fee_heads', 'ledger_accounts']);
    }
    if (is_string($userId)) {
        DB::connection('pgsql_owner')->table('users')->where('id', $userId)->delete();
    }
}

it('a fee-head save and an archive of its account at once: the archive waits and is refused', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        [$income, $concession] = racedHeadAccounts($school);

        // The other side saves a head as SaveFeeHead does: each account FOR SHARE, then the head, held open.
        $holder = RaceHolder::start('fees_head_save_race_holder', <<<'PHP'
            $pdo->prepare('select id from ledger_accounts where id in (?, ?) order by id for share')->execute([$c['income'], $c['concession']]);
            $pdo->prepare("insert into fee_heads (id, school_id, code, name, basis, applies_to, income_account_id, concession_account_id, position, created_at, updated_at) values (?, ?, 'RACE', 'Race', 'ad_hoc', 'all', ?, ?, 1, now(), now())")
                ->execute([$c['head'], $c['school'], $c['income'], $c['concession']]);
            echo 'saving';
            PHP, ['school' => $school->id, 'income' => $income->id, 'concession' => $concession->id, 'head' => (string) Str::uuid7()]);

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(ArchiveAccount::class)->handle($income));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('saving')
            ->and($refusal)->toBe('account|ledger.account.in_use')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($income->fresh()?->archived_at)->toBeNull();
    } finally {
        $holder?->close();
        purgeRacedHeads($school);
    }
});

it('a fee-head save waits for an archive of its account in progress, then refuses the account', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        [$income, $concession] = racedHeadAccounts($school);

        // The other side archives the account (as ArchiveAccount does, having found it unused) and holds it open;
        // this side's SaveFeeHead takes its share lock, waits, and then finds no live postable account.
        $holder = RaceHolder::start('fees_account_archive_race_holder', <<<'PHP'
            $pdo->prepare('update ledger_accounts set archived_at = now() where id = ?')->execute([$c['account']]);
            echo 'archiving';
            PHP, ['school' => $school->id, 'account' => $income->id]);

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(SaveFeeHead::class)->handle([
            'code' => 'RACE', 'name' => 'Race', 'basis' => 'ad_hoc', 'applies_to' => 'all',
            'income_account_id' => $income->id, 'concession_account_id' => $concession->id,
        ]));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('archiving')
            ->and($refusal)->toBe('income_account_id|fees.head.income_account_invalid')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(FeeHead::query()->count())->toBe(0);
    } finally {
        $holder?->close();
        purgeRacedHeads($school);
    }
});

it('two fee heads added at once never share a position: the second waits for the first', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        [$income, $concession] = racedHeadAccounts($school);

        // The other side adds a head as SaveFeeHead does: the school's head-list lock, then the head at position 1,
        // held open; this side's save waits on the lock, then puts its head after it.
        $holder = RaceHolder::start('fees_head_position_race_holder', <<<'PHP'
            $pdo->prepare("select pg_advisory_xact_lock(hashtext(?))")->execute(['fee_heads:'.$c['school']]);
            $pdo->prepare("insert into fee_heads (id, school_id, code, name, basis, applies_to, income_account_id, concession_account_id, position, created_at, updated_at) values (?, ?, 'ONE', 'One', 'ad_hoc', 'all', ?, ?, 1, now(), now())")
                ->execute([$c['head'], $c['school'], $c['income'], $c['concession']]);
            echo 'adding';
            PHP, ['school' => $school->id, 'income' => $income->id, 'concession' => $concession->id, 'head' => (string) Str::uuid7()]);

        $started = microtime(true);
        $two = app(SaveFeeHead::class)->handle([
            'code' => 'TWO', 'name' => 'Two', 'basis' => 'ad_hoc', 'applies_to' => 'all',
            'income_account_id' => $income->id, 'concession_account_id' => $concession->id,
        ]);
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('adding')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($two->position)->toBe(2);
    } finally {
        $holder?->close();
        purgeRacedHeads($school);
    }
});

it('checks fees.setup.manage itself to save, archive or restore a head or a concession type (phase C review M9)', function (): void {
    [$a] = twoSchools();
    feesStartedIn($a);
    $head = app(SaveFeeHead::class)->handle(headData());
    $type = app(SaveConcessionType::class)->handle(['name' => 'Merit']);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);

    foreach ([$principal, $facilitator] as $user) {
        ActsInSchool::signedIn($a, $user);
        expect(fn () => app(SaveFeeHead::class)->handle(headData(['code' => 'BUS', 'name' => 'Bus'])))->toThrow(AuthorizationException::class)
            ->and(fn () => app(SaveFeeHead::class)->handle(['name' => 'Renamed'], $head))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ArchiveFeeHead::class)->handle($head))->toThrow(AuthorizationException::class)
            ->and(fn () => app(RestoreFeeHead::class)->handle($head))->toThrow(AuthorizationException::class)
            ->and(fn () => app(SaveConcessionType::class)->handle(['name' => 'Sibling two']))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ArchiveConcessionType::class)->handle($type))->toThrow(AuthorizationException::class)
            ->and(fn () => app(RestoreConcessionType::class)->handle($type))->toThrow(AuthorizationException::class);
    }
    expect([$head->refresh()->name, $head->archived_at, $type->refresh()->archived_at, FeeHead::query()->where('code', 'BUS')->exists()])->toBe(['Trip', null, null, false]);
});
