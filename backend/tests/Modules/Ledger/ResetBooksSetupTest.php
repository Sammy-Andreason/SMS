<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\CompleteBooksSetup;
use App\Modules\Ledger\Actions\ResetBooksSetup;
use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Contracts\BooksSetup as BooksSetupContract;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Audit\Models\PlatformAuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Database\Transactions;
use App\Platform\Identity\Models\User;
use App\Platform\Numbering\Numbering;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Postings;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * A mistyped start month or switch-over date before go-live (Phase B review I7): the platform owner resets Books
 * setup from the console, only while nothing is posted, back to the state before setup, and audited; the accountant
 * then runs setup again. Never from a screen, and never on its own.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school whose accountant has completed Books setup (January start, switched over on 1 November 2026), and the
 * accountant.
 *
 * @return array{School, User}
 */
function setUpSchool(): array
{
    $school = School::factory()->create(['slug' => 'reset-'.Str::lower(Str::random(8))]);
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    completeBooksAs($school, $accountant);

    return [$school, $accountant];
}

function completeBooksAs(School $school, User $accountant, string $yearStartsOn = '2026-01-01'): void
{
    ActsInSchool::signedIn($school, $accountant);
    app(CompleteBooksSetup::class)->handle(CarbonImmutable::parse($yearStartsOn), CarbonImmutable::parse('2026-11-01'), ['Bank of Bhutan']);
}

/** ledger:reset-books for $school as the platform owner runs it; its exit code. */
function resetBooksCommand(School $school, ?string $reason = 'Typed the wrong start month', bool $confirm = true): int
{
    app(CurrentSchool::class)->clear();
    ActsInSchool::none();
    $command = command('ledger:reset-books', ['--school' => $school->slug, ...($reason === null ? [] : ['--reason' => $reason])]);
    if ($reason !== null) {
        $command->expectsConfirmation(__('ledger.books.reset.confirm', ['school' => $school->slug]), $confirm ? 'yes' : 'no');
    }

    return $command->run();
}

/**
 * The running test's artisan call, typed.
 *
 * @param  array<string, mixed>  $parameters
 */
function command(string $command, array $parameters): PendingCommand
{
    $pending = http()->artisan($command, $parameters);

    return $pending instanceof PendingCommand ? $pending : throw new LogicException('The command ran without being mocked.');
}

/** The reset Action in $school, from the console's side (no one signed in); the refusal as "field|key", or null. */
function resetRefusal(School $school, string $reason = 'Typed the wrong start month'): ?string
{
    ActsInSchool::none();

    return inSchool($school, fn () => refusedWith(fn () => app(ResetBooksSetup::class)->handle($reason)));
}

it('keeps the switch-over date once Books setup has saved it', function (): void {
    setUpSchool();

    // M2: the date the books start is written once; no save moves it or clears it (a reset is the only way back).
    expect(refusedWith(fn () => app(SaveSetting::class)->handle('ledger.switch_over_date', '2020-05-17')))->toBe('ledger.switch_over_date|settings.write_once')
        ->and(refusedWith(fn () => app(SaveSetting::class)->handle('ledger.switch_over_date', null)))->toBe('ledger.switch_over_date|settings.write_once')
        ->and(app(BooksSetupContract::class)->switchOverDate()?->toDateString())->toBe('2026-11-01');
});

it('resets Books setup from the console back to before setup, audited, so the accountant can set it up again', function (): void {
    [$school, $accountant] = setUpSchool();
    $template = ApplyChartTemplate::template();

    expect(resetBooksCommand($school))->toBe(0);

    inSchool($school, function () use ($template): void {
        expect(LedgerAccount::query()->count())->toBe(0)
            ->and(AccountMapping::query()->count())->toBe(0)
            ->and(FiscalYear::query()->count())->toBe(0)
            ->and(FiscalPeriod::query()->count())->toBe(0)
            ->and(SchoolSetting::query()->where('key', 'ledger.switch_over_date')->count())->toBe(0)
            ->and(SchoolModule::query()->where('module_key', 'ledger')->count())->toBe(0)
            ->and(app(BooksSetupContract::class)->isComplete())->toBeFalse();

        $event = AuditEvent::query()->where('action', ResetBooksSetup::AUDIT)->sole();
        expect($event->reason)->toBe('Typed the wrong start month')
            ->and($event->before)->toEqual(['switch_over_date' => '2026-11-01', 'years' => ['2026', '2027'], 'accounts' => count($template['accounts']), 'mappings' => count($template['mappings'])])
            // Each row removed is audited as its own delete too.
            ->and(AuditEvent::query()->where('action', 'ledger.fiscal_year.deleted')->count())->toBe(2)
            ->and(AuditEvent::query()->where('action', 'ledger.account.deleted')->count())->toBe(count($template['accounts']));
    });
    expect(PlatformAuditEvent::query()->where('action', ResetBooksSetup::AUDIT)->where('school_id_ref', $school->id)->sole()->reason)->toBe('Typed the wrong start month');

    // Setup again, with the start month it should have had: a new year, and the ledger switched on again (R2).
    completeBooksAs($school, $accountant, '2026-07-01');
    expect(FiscalYear::query()->pluck('name')->all())->toBe(['2026-27'])
        ->and(app(SchoolModules::class)->isOn('ledger'))->toBeTrue();
});

it('refuses a reset once anything is posted, a journal number taken or a month closed', function (): void {
    // A journal posted.
    [$posted] = setUpSchool();
    inSchool($posted, fn () => Postings::post(Postings::charge((string) Str::uuid7(), 100, '2026-11-15')));
    expect(resetRefusal($posted))->toBe('form|ledger.books.reset.posted');

    // A journal number taken and kept, with no journal (a counter the books handed out).
    ChecksBooksAfterEach::leaveUnchecked('a journal number is taken with no journal on purpose');
    [$numbered] = setUpSchool();
    inSchool($numbered, fn () => Transactions::run(fn (): int => app(Numbering::class)->next('journal', '2026')));
    expect(resetRefusal($numbered))->toBe('form|ledger.books.reset.posted');

    // A month closed (and reopened): its events are insert-only, so its months stay.
    [$closed, $accountant] = setUpSchool();
    ActsInSchool::signedIn($closed, $accountant);
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-01-01')->sole());
    expect(resetRefusal($closed))->toBe('form|ledger.books.reset.months_closed');

    foreach ([$posted, $numbered, $closed] as $school) {
        expect(inSchool($school, fn (): bool => app(BooksSetupContract::class)->isComplete()))->toBeTrue();
    }
});

it('refuses a reset of books not set up, without a reason, or while a module uses the books', function (): void {
    $bare = School::factory()->create();
    expect(resetRefusal($bare))->toBe('form|ledger.books.not_set_up');

    [$school] = setUpSchool();
    expect(resetRefusal($school, '   '))->toBe('reason|ledger.books.reset.reason_required');

    // An account a module points at (a fee head's income account, C1).
    $tuition = inSchool($school, fn (): string => LedgerAccount::query()->where('code', '4010')->sole()->id);
    $usage = new class($tuition) implements AccountUsage
    {
        public function __construct(public string $used) {}

        public function usesAccount(string $accountId): bool
        {
            return $accountId === $this->used;
        }
    };
    app()->instance('tests.usage', $usage);
    app()->tag(['tests.usage'], ChartAccounts::USAGE_TAG);
    expect(resetRefusal($school))->toBe('form|ledger.books.reset.accounts_in_use');
    $usage->used = '';

    // A module that requires the ledger, switched on (or off: its row stays).
    Fixtures::enableNeedsLedger();
    [$other] = setUpSchool();
    inSchool($other, fn () => SchoolModule::factory()->create(['module_key' => 'needs_ledger', 'enabled_at' => now()]));
    expect(resetRefusal($other))->toBe('module|settings.module.required_by')
        ->and(inSchool($other, fn (): int => LedgerAccount::query()->count()))->toBeGreaterThan(0);
});

it('runs from the console only for one named school, with a reason, once confirmed', function (): void {
    [$school] = setUpSchool();

    // One school at a time, by name: there is no --all-schools.
    expect(fn () => command('ledger:reset-books', ['--all-schools' => true, '--reason' => 'No'])->run())->toThrow(InvalidOptionException::class)
        ->and(command('ledger:reset-books', ['--reason' => 'No'])->run())->toBe(2)
        ->and(command('ledger:reset-books', ['--school' => 'no-such-school', '--reason' => 'No'])->run())->toBe(1)
        ->and(resetBooksCommand($school, reason: null))->toBe(2)
        // Not confirmed: nothing happens.
        ->and(resetBooksCommand($school, confirm: false))->toBe(1)
        ->and(inSchool($school, fn (): bool => app(BooksSetupContract::class)->isComplete()))->toBeTrue();

    // A refusal is printed and exits non-zero.
    inSchool($school, fn () => Postings::post(Postings::charge((string) Str::uuid7(), 100, '2026-11-15')));
    app(CurrentSchool::class)->clear();
    command('ledger:reset-books', ['--school' => $school->slug, '--reason' => 'Typed the wrong year'])
        ->expectsConfirmation(__('ledger.books.reset.confirm', ['school' => $school->slug]), 'yes')
        ->expectsOutputToContain(__('ledger.books.reset.posted'))
        ->assertExitCode(1);
});

it('refuses a reset from anywhere but the console', function (): void {
    [$school] = setUpSchool();
    $app = app();
    $set = fn (?bool $inConsole) => (fn () => $this->isRunningInConsole = $inConsole)->call($app);

    try {
        // A web request or a queued job in a worker would not be the owner at the console.
        $set(false);
        expect(resetRefusal($school))->toBe('form|ledger.books.reset.console_only');
    } finally {
        $set(null);
    }

    expect(inSchool($school, fn (): bool => app(BooksSetupContract::class)->isComplete()))->toBeTrue();
});

/*
 * A reset and the nightly EnsureNextFiscalYear at once, on two connections: the other side holds the lock every
 * year's create takes (as CreateFiscalYear does while it makes next year) and inserts that year; the reset waits for
 * it, then sees and removes the year too, so no year is left behind with the rest of setup gone.
 */
it('makes a reset wait for a financial year being made, then removes that year too', function (): void {
    $school = null;
    $holder = null;
    $accountant = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create(['slug' => 'reset-race-'.Str::lower(Str::random(6))]);
        $accountant = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($accountant);
        app()->instance(AccessContext::class, new AccessContext($accountant->id, [Role::Accountant], null, [], null, app(PermissionRegistry::class)));
        app(CompleteBooksSetup::class)->handle(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-11-01'), ['Bank of Bhutan']);
        app()->forgetInstance(AccessContext::class);
        Auth::guard('web')->forgetUser();
        expect(FiscalYear::query()->pluck('name')->all())->toBe(['2026', '2027']);

        $holder = RaceHolder::start('ledger_reset_year_race_holder', <<<'PHP'
            $pdo->prepare("select pg_advisory_xact_lock(hashtext(?))")->execute(['fiscal_years:'.$c['school']]);
            $pdo->prepare("insert into fiscal_years (id, school_id, name, starts_on, ends_on, created_at, updated_at) values (?, ?, '2028', '2028-01-01', '2028-12-31', now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'making';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);

        $started = microtime(true);
        app(ResetBooksSetup::class)->handle('Typed the wrong start month');
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('making')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(FiscalYear::query()->count())->toBe(0)
            ->and(app(BooksSetupContract::class)->isComplete())->toBeFalse();
    } finally {
        $holder?->close();
        app()->forgetInstance(AccessContext::class);
        $schoolId = $school?->id;
        RaceConnection::close($school, function (): void {
            SchoolModule::query()->get()->each(fn (SchoolModule $row) => $row->delete());
            AccountMapping::query()->get()->each(fn (AccountMapping $row) => $row->delete());
            LedgerAccount::query()->orderByDesc('code')->get()->each(fn (LedgerAccount $row) => $row->delete());
            FiscalPeriod::query()->get()->each(fn (FiscalPeriod $row) => $row->delete());
            FiscalYear::query()->get()->each(fn (FiscalYear $row) => $row->delete());
        });
        if ($schoolId !== null) {
            DB::connection('pgsql_owner')->table('platform_audit_events')->where('school_id_ref', $schoolId)->delete();
        }
        $accountant?->delete();
    }
});
