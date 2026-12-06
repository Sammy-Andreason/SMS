<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Livewire\BooksSetup;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\Payables\Livewire\Start;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function payablesAreOn(): bool
{
    return app(SchoolModules::class)->isOn('payables');
}

it('payables cannot be switched on before books setup', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    ActsInSchool::signedIn($a, $accountant);

    expect(refusedWith(fn () => app(SwitchPayablesOn::class)->handle()))->toBe('form|payables.start.books_not_set_up')
        ->and(payablesAreOn())->toBeFalse();

    // Nor round the start page: with the ledger's switch on (as if set some other way), the readiness still asks
    // whether Books setup is complete, for the accountant's first switch-on and the school admin's alike.
    SchoolModule::query()->create(['module_key' => 'ledger', 'enabled_at' => now()]);
    app(SchoolModules::class)->forget();
    expect(refusedWith(fn () => app(SwitchModule::class)->switchOnAtSetup('payables')))->toBe('module|payables.start.books_not_set_up');

    ActsInSchool::none();
    ActsInSchool::setupAdmin($a);
    expect(refusedWith(fn () => app(SwitchModule::class)->handle('payables', true)))->toBe('module|payables.start.books_not_set_up')
        ->and(payablesAreOn())->toBeFalse();
});

it('payables need the payable and tax mappings to switch on', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    ActsInSchool::setupAdmin($a);

    // A chart where the tax deducted mapping resolves to no live account (ChartAccounts::idsForMappings leaves it out).
    $real = app(ChartAccounts::class);
    app()->instance(ChartAccounts::class, new readonly class($real) implements ChartAccounts
    {
        public function __construct(private ChartAccounts $real) {}

        public function idForSystemKey(string $key): ?string
        {
            return $this->real->idForSystemKey($key);
        }

        public function idForMapping(string $key): ?string
        {
            return $key === 'payables.tax_withheld' ? null : $this->real->idForMapping($key);
        }

        public function idsForMappings(array $keys): array
        {
            return array_diff_key($this->real->idsForMappings($keys), ['payables.tax_withheld' => true]);
        }

        public function postable(AccountType $type): array
        {
            return $this->real->postable($type);
        }

        public function isPostable(string $accountId, ?AccountType $type = null): bool
        {
            return $this->real->isPostable($accountId, $type);
        }

        public function lockPostable(string $accountId, ?AccountType $type = null): bool
        {
            return $this->real->lockPostable($accountId, $type);
        }

        public function purchaseAccounts(): array
        {
            return $this->real->purchaseAccounts();
        }

        public function lockPurchaseAccount(string $accountId): bool
        {
            return $this->real->lockPurchaseAccount($accountId);
        }

        public function labels(array $accountIds): array
        {
            return $this->real->labels($accountIds);
        }
    });

    expect(refusedWith(fn () => app(SwitchModule::class)->handle('payables', true)))->toBe('module|payables.start.mapping_missing')
        ->and(payablesAreOn())->toBeFalse();
});

it('switches payables on from its start page, once, for whoever keeps suppliers', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);

    $started = Livewire::test(Start::class)->assertSee(__('payables.start.switch_on'))->call('save');
    $started->assertHasNoErrors();
    $started->assertRedirect();
    expect(payablesAreOn())->toBeTrue();
    Livewire::test(Start::class)->assertSee(__('payables.start.on'))->assertSee(route('payables.suppliers', ['school' => $a]));

    // Switched off by the school admin, it stays off for the accountant (R2): the page says so.
    ActsInSchool::setupAdmin($a);
    app(SwitchModule::class)->handle('payables', false);
    ActsInSchool::signedIn($a, $accountant);
    app(SwitchPayablesOn::class)->handle();
    expect(payablesAreOn())->toBeFalse();
    Livewire::test(Start::class)->assertSee(__('payables.start.off_hint'));

    // The principal does not keep suppliers.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    expect(fn () => app(SwitchPayablesOn::class)->handle())->toThrow(AuthorizationException::class);
});

it('a route of payables is not found while it is off', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $slug = $a->slug;
    ActsInSchool::none();

    // Only the start page answers while Payables is off (it has no module:payables): the rest are the module's.
    http()->actingAs($accountant)->get("/s/{$slug}/payables/start")->assertOk()->assertSee(__('payables.start.title'));
    http()->actingAs($accountant)->get("/s/{$slug}/payables/suppliers")->assertNotFound();
    http()->actingAs($accountant)->get("/s/{$slug}/payables/suppliers/new")->assertNotFound();
    // The start page is the accountant's alone (payables.supplier.manage).
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($a, $role))->get("/s/{$slug}/payables/start")->assertForbidden();
    }

    // Books setup's done page links the start page; the navigation shows only the start entry.
    ActsInSchool::signedIn($a, $accountant);
    Livewire::test(BooksSetup::class)->assertSee(__('payables.module.name'))->assertSee(route('payables.start', ['school' => $a]));
    $routes = fn (): array => inSchool($a, fn (): array => array_map(
        fn (NavItem $item): string => $item->route,
        app(Navigation::class)->for(app(SchoolAccess::class)->resolve($accountant, $a)),
    ));
    expect($routes())->toContain('payables.start')
        ->and($routes())->not->toContain('payables.suppliers');

    app(SwitchPayablesOn::class)->handle();
    ActsInSchool::none();
    http()->actingAs($accountant)->get("/s/{$slug}/payables/suppliers")->assertOk();

    // On, Payables is still one entry for the accountant (as Fees is, review M6): the start page, current on the
    // supplier, bill and opening bill pages too (E2a, E2b).
    $entry = inSchool($a, fn (): ?NavItem => collect(app(Navigation::class)->for(app(SchoolAccess::class)->resolve($accountant, $a)))
        ->first(fn (NavItem $item): bool => str_starts_with($item->route, 'payables.')));
    expect($routes())->not->toContain('payables.suppliers')
        ->and($entry?->route)->toBe('payables.start')
        ->and($entry?->active)->toBe(['payables.start', 'payables.suppliers', 'payables.suppliers.*', 'payables.bills', 'payables.bills.*', 'payables.opening', 'payables.pay', 'payables.payments', 'payables.payments.*', 'payables.petty_cash', 'payables.petty_cash.*']);
});
