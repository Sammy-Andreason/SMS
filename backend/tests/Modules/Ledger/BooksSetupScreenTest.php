<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\CompleteBooksSetup;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Contracts\BooksSetup as BooksSetupContract;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Livewire\BooksSetup;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\Postings;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * Books setup completed in $school by $user, through the Action, as the screen's last step runs it.
 *
 * @param  list<string>  $banks
 */
function completeBooks(School $school, User $user, string $yearStartsOn = '2026-01-01', string $switchOver = '2026-11-01', array $banks = ['Bank of Bhutan']): void
{
    ActsInSchool::signedIn($school, $user);
    app(CompleteBooksSetup::class)->handle(CarbonImmutable::parse($yearStartsOn), CarbonImmutable::parse($switchOver), $banks);
}

function ledgerIsOn(): bool
{
    return app(SchoolModules::class)->isOn('ledger');
}

it('completes setup in three steps', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    ActsInSchool::signedIn($a, $accountant);
    $templateAccounts = count(ApplyChartTemplate::template()['accounts']);

    // Step 1: the defaults are January (D35) and the first of this month (D46).
    $screen = Livewire::test(BooksSetup::class)
        ->assertSet('step', 'year')
        ->assertSet('startMonth', '1')
        ->assertSet('switchOverDate', '2026-11-01')
        ->set('startMonth', '7')
        ->call('next');
    $screen->assertHasNoErrors();
    // Step 2: the accounts the template will create; nothing is written yet.
    $screen->assertSet('step', 'chart')
        ->assertSee('Fees receivable')->assertSee('Opening balance equity')
        ->call('next')
        // Step 3: the bank account, by default the template's name (D44), and Cash on hand and Petty cash.
        ->assertSet('step', 'banks')
        ->assertSet('bankAccounts', ['Bank account 1'])
        ->assertSee('Cash on hand')->assertSee('Petty cash');

    expect(LedgerAccount::query()->count())->toBe(0)
        ->and(FiscalYear::query()->count())->toBe(0)
        ->and(ledgerIsOn())->toBeFalse();

    $screen->set('bankAccounts.0', 'Bank of Bhutan')
        ->call('addBank')
        ->set('bankAccounts.1', 'Bhutan National Bank')
        ->call('save');
    $screen->assertHasNoErrors();

    // One year, July 2026 to June 2027, that holds the switch-over date; its twelve months. It ends more than sixty
    // days after today, so no later year is made yet.
    $year = FiscalYear::query()->sole();
    expect([$year->name, $year->starts_on->toDateString(), $year->ends_on->toDateString()])->toBe(['2026-27', '2026-07-01', '2027-06-30'])
        ->and(FiscalPeriod::query()->count())->toBe(12)
        // The chart, with the template's bank renamed and one more bank added.
        ->and(LedgerAccount::query()->count())->toBe($templateAccounts + 1)
        ->and(LedgerAccount::query()->where('money_kind', MoneyKind::Bank)->orderBy('code')->pluck('name', 'code')->all())
        ->toBe(['1100' => 'Bank of Bhutan', '1110' => 'Bhutan National Bank'])
        ->and(app(Settings::class)->dateOrNull('ledger.switch_over_date')?->toDateString())->toBe('2026-11-01')
        ->and(app(BooksSetupContract::class)->isComplete())->toBeTrue()
        ->and(app(BooksSetupContract::class)->switchOverDate()?->toDateString())->toBe('2026-11-01')
        // And the ledger is switched on.
        ->and(ledgerIsOn())->toBeTrue();
});

it('only the accountant may run setup', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);

    http()->actingAs($accountant)->get("/s/{$a->slug}/books/setup")->assertOk()->assertSee(__('ledger.books.title'));

    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        http()->actingAs($user)->get("/s/{$a->slug}/books/setup")->assertForbidden();

        // The Action refuses them too, whatever screen calls it.
        expect(fn () => completeBooks($a, $user))->toThrow(AuthorizationException::class);
        ActsInSchool::none();
    }

    ActsInSchool::asSupport($a);
    expect(fn () => app(CompleteBooksSetup::class)->handle(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-11-01'), ['Bank']))
        ->toThrow(AuthorizationException::class)
        ->and(inSchool($a, fn (): int => LedgerAccount::query()->count()))->toBe(0);
});

it('shows Books setup in the navigation while the ledger is off', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    $routes = fn (): array => inSchool($a, fn (): array => array_map(
        fn (NavItem $item): string => $item->route,
        app(Navigation::class)->for(app(SchoolAccess::class)->resolve($accountant, $a)),
    ));

    // The ledger's start route is the way it gets switched on, so its entry shows before the ledger is on.
    expect($routes())->toContain('ledger.books.setup');

    // But only to whoever holds its permission.
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        expect(inSchool($a, fn (): array => array_map(
            fn (NavItem $item): string => $item->route,
            app(Navigation::class)->for(app(SchoolAccess::class)->resolve($user, $a)),
        )))->not->toContain('ledger.books.setup');
    }

    completeBooks($a, $accountant);
    ActsInSchool::none();
    expect($routes())->toContain('ledger.books.setup');
});

it('a module that needs the ledger cannot be switched on before setup', function (): void {
    Fixtures::enableNeedsLedger();
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    $switch = function (User $user, string $module) use ($a): void {
        ActsInSchool::signedIn($a, $user);
        app(SwitchModule::class)->handle($module, true);
    };

    // The ledger is off: the module that requires it is refused.
    expect(refusedWith(fn () => $switch($admin, 'needs_ledger')))->toBe('module|settings.module.requires')
        // The ledger itself cannot be switched on before Books setup (BooksReady).
        ->and(refusedWith(fn () => $switch($admin, 'ledger')))->toBe('module|ledger.books.not_set_up');

    // A ledger forced on without setup: the module's own readiness still refuses, through the BooksSetup contract.
    inSchool($a, fn () => SchoolModule::factory()->create(['module_key' => 'ledger', 'enabled_at' => now()]));
    expect(refusedWith(fn () => $switch($admin, 'needs_ledger')))->toBe('module|ledger.books.not_set_up');

    // Books setup done (the ledger row was there already, so the setup leaves it as it is): now it may.
    completeBooks($a, $accountant);
    $switch($accountant, 'needs_ledger');
    expect(app(SchoolModules::class)->isOn('needs_ledger'))->toBeTrue();
});

it('refuses a switch-over date that is not the first of a month', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);

    expect(refusedWith(fn () => completeBooks($a, $accountant, switchOver: '2026-11-15')))->toBe('switch_over_date|ledger.books.switch_over_not_first')
        // The first year must hold the switch-over date.
        ->and(refusedWith(fn () => completeBooks($a, $accountant, yearStartsOn: '2025-01-01')))->toBe('year_starts_on|ledger.books.year_must_hold_switch_over')
        ->and(refusedWith(fn () => completeBooks($a, $accountant, yearStartsOn: '2026-12-01')))->toBe('year_starts_on|ledger.books.year_must_hold_switch_over')
        // A bank account needs a name.
        ->and(refusedWith(fn () => completeBooks($a, $accountant, banks: [])))->toBe('bank_accounts.0|ledger.account.name_required')
        ->and(refusedWith(fn () => completeBooks($a, $accountant, banks: ['Bank of Bhutan', '  '])))->toBe('bank_accounts.1|ledger.account.name_required')
        // At most MAX_BANKS at setup; more are added later.
        ->and(refusedWith(fn () => completeBooks($a, $accountant, banks: array_map(fn (int $n): string => "Bank {$n}", range(1, CompleteBooksSetup::MAX_BANKS + 1)))))
        ->toBe('bank_accounts.'.CompleteBooksSetup::MAX_BANKS.'|ledger.books.too_many_banks')
        ->and(LedgerAccount::query()->count())->toBe(0)
        ->and(FiscalYear::query()->count())->toBe(0)
        ->and(app(BooksSetupContract::class)->isComplete())->toBeFalse()
        ->and(app(BooksSetupContract::class)->switchOverDate())->toBeNull();

    // On the screen the first step refuses it, under its field, and does not move on.
    ActsInSchool::signedIn($a, $accountant);
    $screen = Livewire::test(BooksSetup::class)->set('switchOverDate', '2026-11-15')->call('next');
    $screen->assertHasErrors('switchOverDate');
    $screen->assertSet('step', 'year')->set('switchOverDate', 'not a date')->call('next');
    $screen->assertHasErrors('switchOverDate');
    $screen->assertSet('step', 'year');

    // A blank bank name shows under its own field.
    Livewire::test(BooksSetup::class)
        ->call('next')->call('next')
        ->set('bankAccounts.0', ' ')
        ->call('save')
        ->assertHasErrors('bankAccounts.0');

    // Something that is not text, sent in place of a name, is refused under its field, not a server error.
    $screen = Livewire::test(BooksSetup::class)->call('next')->call('next')->set('bankAccounts.0', ['not', 'a', 'name'])->call('save');
    $screen->assertOk();
    $screen->assertHasErrors('bankAccounts.0');
    expect(LedgerAccount::query()->count())->toBe(0);
});

it('setup with last year\'s switch-over date posts today', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);

    // Today is 15 November 2026; the year starts in March, and the books switch over on 1 January 2026, inside
    // March 2025 to February 2026. Setup makes that year and every next one until one ends more than sixty days
    // after today (design 9.1), so today has its open month at once, not after the nightly job.
    completeBooks($a, $accountant, yearStartsOn: '2025-03-01', switchOver: '2026-01-01');

    expect(FiscalYear::query()->orderBy('starts_on')->pluck('name')->all())->toBe(['2025-26', '2026-27'])
        ->and(FiscalPeriod::query()->count())->toBe(24)
        ->and(Postings::post(Postings::charge((string) Str::uuid7(), 100, '2026-11-15'))->journalNo)->toBe('JV-2026-27-000001');

    // A year that ends within sixty days of today has the next one made too.
    [$b] = twoSchools();
    completeBooks($b, ActsInSchool::userWithRole($b, Role::Accountant));
    expect(FiscalYear::query()->orderBy('starts_on')->pluck('name')->all())->toBe(['2026', '2027']);
});

it('refuses a switch-over date before last financial year, or more than twelve months ahead', function (): void {
    [$a, $b] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);

    // Today is 15 November 2026 and the year starts in January: 1 January 2025 to 1 November 2027.
    expect(refusedWith(fn () => completeBooks($a, $accountant, yearStartsOn: '2024-01-01', switchOver: '2024-12-01')))->toBe('switch_over_date|ledger.books.switch_over_out_of_range')
        ->and(refusedWith(fn () => completeBooks($a, $accountant, yearStartsOn: '1990-01-01', switchOver: '1990-01-01')))->toBe('switch_over_date|ledger.books.switch_over_out_of_range')
        ->and(refusedWith(fn () => completeBooks($a, $accountant, yearStartsOn: '2027-01-01', switchOver: '2027-12-01')))->toBe('switch_over_date|ledger.books.switch_over_out_of_range')
        ->and(refusedWith(fn () => completeBooks($a, $accountant, yearStartsOn: '2090-01-01', switchOver: '2090-01-01')))->toBe('switch_over_date|ledger.books.switch_over_out_of_range')
        ->and(FiscalYear::query()->count())->toBe(0);

    // Both ends are in: the start of last year, and twelve months ahead.
    completeBooks($a, $accountant, yearStartsOn: '2025-01-01', switchOver: '2025-01-01');
    expect(FiscalYear::query()->orderBy('starts_on')->pluck('name')->all())->toBe(['2025', '2026', '2027']);
    completeBooks($b, ActsInSchool::userWithRole($b, Role::Accountant), yearStartsOn: '2027-01-01', switchOver: '2027-11-01');
    expect(FiscalYear::query()->pluck('name')->all())->toBe(['2027']);

    // On the screen the first step refuses it under its field.
    [$c] = twoSchools();
    ActsInSchool::signedIn($c, ActsInSchool::userWithRole($c, Role::Accountant));
    $screen = Livewire::test(BooksSetup::class)->set('switchOverDate', '2024-12-01')->call('next');
    $screen->assertHasErrors('switchOverDate');
    $screen->assertSet('step', 'year');
});

it('finishes setup but leaves the ledger off when the school admin switched it off meanwhile', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    // A school_modules row with enabled_at null, as the school admin's switch-off leaves (here before setup ends).
    inSchool($a, fn () => SchoolModule::factory()->create(['module_key' => 'ledger', 'enabled_at' => null]));

    completeBooks($a, $accountant);

    expect(app(BooksSetupContract::class)->isComplete())->toBeTrue()
        ->and(ledgerIsOn())->toBeFalse();
    Livewire::test(BooksSetup::class)->assertSee(__('ledger.books.ledger_off'))->assertSee(__('ledger.books.ledger_off_hint'));
});

it('shows the finished setup read-only and refuses a second run', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    completeBooks($a, $accountant, banks: ['Bank of Bhutan']);

    Livewire::test(BooksSetup::class)
        ->assertSee(__('ledger.books.done_title'))
        ->assertSee('Bank of Bhutan')->assertSee('Cash on hand')->assertSee('Petty cash')
        ->assertSee('2026')
        ->assertSee(__('ledger.books.ledger_on'))
        ->assertDontSee(__('ledger.books.save'))
        // A save sent anyway is refused by the Action, and nothing changes.
        ->call('save')
        ->assertHasErrors('formError');

    expect(refusedWith(fn () => completeBooks($a, $accountant, banks: ['Another bank'])))->toBe('form|ledger.books.already_set_up')
        ->and(FiscalYear::query()->orderBy('starts_on')->pluck('name')->all())->toBe(['2026', '2027'])
        ->and(LedgerAccount::query()->where('money_kind', MoneyKind::Bank)->count())->toBe(1);

    // Another run that got as far as the year first (or committed meanwhile) is refused the same way.
    [$b] = twoSchools();
    $other = ActsInSchool::userWithRole($b, Role::Accountant);
    inSchool($b, fn () => app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2026-01-01')));
    expect(refusedWith(fn () => completeBooks($b, $other)))->toBe('form|ledger.books.already_set_up')
        ->and(LedgerAccount::query()->count())->toBe(0);
    ActsInSchool::signedIn($a, $accountant);

    // Switched off by the school admin later: the page says so, and the accountant cannot switch it back on (R2).
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    ActsInSchool::signedIn($a, $admin);
    app(SwitchModule::class)->handle('ledger', false);
    ActsInSchool::signedIn($a, $accountant);
    Livewire::test(BooksSetup::class)->assertSee(__('ledger.books.ledger_off'));
});
