<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\CompleteBooksSetup;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * Two Books setups at once, on two real connections outside the test's wrapping transaction. The other process
 * stands in for the first setup, holding its transaction open with what it has written so far; this connection's
 * setup sees none of it, gets as far as its own insert, waits there for the other's commit, and is refused with
 * the same message as a second run: one set of books, never two.
 */

beforeEach(function (): void {
    // Setup bounds the switch-over date by today, and makes the years up to sixty days ahead of it.
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** Runs $race with this connection signed in as an accountant of a new committed school, and cleans up after. */
function booksSetupRace(Closure $race): void
{
    $school = null;
    $user = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Accountant], null, [], null, app(PermissionRegistry::class)));

        $race($school);
    } finally {
        app()->forgetInstance(AccessContext::class);
        RaceConnection::close($school, function (): void {
            SchoolSetting::query()->get()->each(fn (SchoolSetting $row) => $row->delete());
            SchoolModule::query()->get()->each(fn (SchoolModule $row) => $row->delete());
            AccountMapping::query()->get()->each(fn (AccountMapping $row) => $row->delete());
            LedgerAccount::query()->orderByDesc('code')->get()->each(fn (LedgerAccount $row) => $row->delete());
            FiscalPeriod::query()->get()->each(fn (FiscalPeriod $row) => $row->delete());
            FiscalYear::query()->get()->each(fn (FiscalYear $row) => $row->delete());
        });
        $user?->delete();
    }
}

function setUpBooks(): ?string
{
    return refusedWith(fn () => app(CompleteBooksSetup::class)->handle(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-11-01'), ['Bank of Bhutan']));
}

it('two setups at once: the second waits at the year and is refused as set up', function (): void {
    booksSetupRace(function (School $school): void {
        $holder = RaceHolder::start('books_setup_year_race_holder', <<<'PHP'
            $pdo->prepare("insert into fiscal_years (id, school_id, name, starts_on, ends_on, created_at, updated_at) values (?, ?, '2026', '2026-01-01', '2026-12-31', now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'made';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);

        $refusal = setUpBooks();

        expect($holder->output())->toBe('made')
            ->and($refusal)->toBe('form|ledger.books.already_set_up')
            ->and(FiscalYear::query()->count())->toBe(1)
            ->and(LedgerAccount::query()->count())->toBe(0)
            ->and(SchoolModule::query()->count())->toBe(0);
    });
});

it('two setups at once: one that meets the other\'s chart is refused as set up too', function (): void {
    booksSetupRace(function (School $school): void {
        // The other got its chart in first (its year a moment later): this side's year goes in, its chart waits.
        $holder = RaceHolder::start('books_setup_chart_race_holder', <<<'PHP'
            $pdo->prepare("insert into ledger_accounts (id, school_id, code, name, type, is_postable, is_control, created_at, updated_at) values (?, ?, '1000', 'Cash and bank', 'asset', false, false, now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'applied';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);

        $refusal = setUpBooks();

        expect($holder->output())->toBe('applied')
            ->and($refusal)->toBe('form|ledger.books.already_set_up')
            // This side's year rolled back with the rest of its setup.
            ->and(FiscalYear::query()->count())->toBe(0)
            ->and(LedgerAccount::query()->pluck('code')->all())->toBe(['1000']);
    });
});
