<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\SaveFeeHead;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\ResetBooksSetup;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeEnrolments;
use Tests\Support\LedgerChart;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function switchFeesOn(string $startMonth = '2026-11-01', bool $remind = false): void
{
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse($startMonth), $remind);
}

function feesAreOn(): bool
{
    return app(SchoolModules::class)->isOn('fees');
}

it('fees cannot be switched on before setup', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    ActsInSchool::signedIn($a, $accountant);

    expect(refusedWith(fn () => switchFeesOn()))->toBe('form|fees.start.books_not_set_up')
        // With no month at all (the start page has none to offer yet), Books setup is still the refusal.
        ->and(refusedWith(fn () => app(SwitchFeesOn::class)->handle(null)))->toBe('form|fees.start.books_not_set_up')
        ->and(FeeHead::query()->count())->toBe(0)
        ->and(FeeConcessionType::query()->count())->toBe(0)
        ->and(app(Settings::class)->dateOrNull('fees.start_month'))->toBeNull()
        ->and(feesAreOn())->toBeFalse();

    // Nor round the start page: with the ledger's switch on (as if set some other way), Fees' readiness still asks
    // whether Books setup is complete, for the accountant's first switch-on and the school admin's alike.
    SchoolModule::query()->create(['module_key' => 'ledger', 'enabled_at' => now()]);
    app(SchoolModules::class)->forget();
    expect(refusedWith(fn () => app(SwitchModule::class)->switchOnAtSetup('fees')))->toBe('module|fees.start.books_not_set_up');

    ActsInSchool::none();
    ActsInSchool::setupAdmin($a);
    expect(refusedWith(fn () => app(SwitchModule::class)->handle('fees', true)))->toBe('module|fees.start.books_not_set_up')
        ->and(feesAreOn())->toBeFalse();
});

it('seeds the default heads on switch-on', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    switchFeesOn();

    $code = fn (string $id): string => LedgerAccount::query()->findOrFail($id)->code;
    $heads = array_map(fn (FeeHead $head): array => [
        $head->position, $head->code, $head->name, $head->basis, $head->applies_to, $code($head->income_account_id), $code($head->concession_account_id), $head->system_key,
    ], FeeHead::query()->orderBy('position')->get()->all());

    // D8, D9 (Hostel and Mess for selected students), D10 (Admission once, on admission); every head's concessions
    // go to 4100 (fees.concessions). The opening balance head is the system's, on Miscellaneous fee income.
    expect($heads)->toBe([
        [1, 'TUI', 'Tuition', FeeBasis::Plan, FeeAppliesTo::All, '4010', '4100', null],
        [2, 'ADM', 'Admission', FeeBasis::OnceOnAdmission, FeeAppliesTo::All, '4020', '4100', null],
        [3, 'DEV', 'Development', FeeBasis::OncePerYear, FeeAppliesTo::All, '4030', '4100', null],
        [4, 'HOS', 'Hostel', FeeBasis::Plan, FeeAppliesTo::Selected, '4040', '4100', null],
        [5, 'MES', 'Mess', FeeBasis::Plan, FeeAppliesTo::Selected, '4050', '4100', null],
        [6, 'ENR', 'Enrichment program', FeeBasis::AdHoc, FeeAppliesTo::All, '4060', '4100', null],
        [7, 'MIS', 'Miscellaneous', FeeBasis::AdHoc, FeeAppliesTo::All, '4090', '4100', null],
        [8, 'OPB', 'Opening balance', FeeBasis::AdHoc, FeeAppliesTo::All, '4090', '4100', 'opening_balance'],
    ])
        // D11.
        ->and(FeeConcessionType::query()->orderBy('name')->pluck('name')->all())->toBe(['Hardship', 'Scholarship', 'Sibling', 'Staff child'])
        ->and(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-11-01')
        ->and(app(Settings::class)->bool('fees.opening_arrears_reminders'))->toBeFalse()
        ->and(feesAreOn())->toBeTrue();

    // Each head and type was audited as it was made.
    expect(auditTextIn($a, FeeHead::query()->where('code', 'TUI')->sole()->id)[0])->toStartWith('fees.head.created ');

    // And the books can no longer be reset (ledger:reset-books): the heads use the chart's accounts. The start month is
    // what the start page itself corrects (ruling C1).
    expect(refusedWith(fn () => app(ResetBooksSetup::class)->handle('A typo before go-live')))->toBe('form|ledger.books.reset.accounts_in_use');
});

it('sets the fees start month and refuses one before the switch-over date', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    // Before the switch-over month (1 November 2026, D53), and not a first of month.
    expect(refusedWith(fn () => switchFeesOn('2026-10-01')))->toBe('start_month|fees.start.before_switch_over')
        ->and(refusedWith(fn () => switchFeesOn('2026-11-15')))->toBe('start_month|fees.start.not_first_of_month')
        ->and(refusedWith(fn () => app(SwitchFeesOn::class)->handle(null)))->toBe('start_month|fees.start.month_required')
        ->and(FeeHead::query()->count())->toBe(0)
        ->and(feesAreOn())->toBeFalse();

    switchFeesOn('2026-12-01', remind: true);

    expect(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-12-01')
        ->and(app(Settings::class)->bool('fees.opening_arrears_reminders'))->toBeTrue()
        ->and(feesAreOn())->toBeTrue();

    // The day-one correction (ruling C1): until the first fee enrolment, the start page sets it again, seeding nothing.
    switchFeesOn('2026-11-01');

    expect(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-11-01')
        ->and(app(Settings::class)->bool('fees.opening_arrears_reminders'))->toBeFalse()
        ->and(FeeHead::query()->count())->toBe(8)
        ->and(refusedWith(fn () => switchFeesOn('2026-10-01')))->toBe('start_month|fees.start.before_switch_over')
        ->and(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-11-01');
});

it('seeds once, however often fees are switched off and on', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    switchFeesOn();

    // The school's own changes to the list stay.
    $tuition = FeeHead::query()->where('code', 'TUI')->sole();
    $tuition->name = 'Tuition fee';
    $tuition->save();
    FeeHead::query()->where('code', 'MIS')->sole()->forceFill(['archived_at' => now()])->save();

    ActsInSchool::none();
    $admin = ActsInSchool::setupAdmin($a);
    app(SwitchModule::class)->handle('fees', false);
    expect(feesAreOn())->toBeFalse();

    // The accountant's start page again: nothing seeded twice, and fees stay off, for the school admin to switch on (R2).
    ActsInSchool::signedIn($a, $accountant);
    switchFeesOn('2026-12-01');
    expect(FeeHead::query()->count())->toBe(8)
        ->and(FeeConcessionType::query()->count())->toBe(4)
        ->and(feesAreOn())->toBeFalse();

    ActsInSchool::signedIn($a, $admin);
    app(SwitchModule::class)->handle('fees', true);
    ActsInSchool::signedIn($a, $accountant);
    switchFeesOn('2026-11-01');

    expect(feesAreOn())->toBeTrue()
        ->and(FeeHead::query()->count())->toBe(8)
        ->and(FeeConcessionType::query()->count())->toBe(4)
        ->and(FeeHead::query()->where('code', 'TUI')->value('name'))->toBe('Tuition fee')
        ->and(FeeHead::query()->where('code', 'MIS')->value('archived_at'))->not->toBeNull();
});

it('lets only the holder of fees.setup.manage switch fees on', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, $role));
        expect(fn () => switchFeesOn())->toThrow(AuthorizationException::class);
    }
    ActsInSchool::none();
    ActsInSchool::asSupport($a);
    expect(fn () => switchFeesOn())->toThrow(AuthorizationException::class)
        ->and(FeeHead::query()->count())->toBe(0)
        ->and(feesAreOn())->toBeFalse();
});

it('refuses to seed a head whose template account is gone, and seeds nothing', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    app(ArchiveAccount::class)->handle(LedgerChart::account('4050'));

    expect(refusedWith(fn () => switchFeesOn()))->toBe('form|fees.start.template_account_missing')
        ->and(FeeHead::query()->count())->toBe(0)
        ->and(FeeConcessionType::query()->count())->toBe(0)
        ->and(app(Settings::class)->dateOrNull('fees.start_month'))->toBeNull()
        ->and(feesAreOn())->toBeFalse();
});

it('freezes the start month at the first fee enrolment', function (): void {
    // Ruling C1: the start page corrects the month until the first fee enrolment bakes it into billing_from.
    ['section' => $section] = FeeEnrolments::school();
    switchFeesOn('2026-12-01', remind: true);
    expect(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-12-01');

    $fe = FeeEnrolments::ensure(FeeEnrolments::enrol($section));
    expect($fe->billing_from->toDateString())->toBe('2026-12-01');

    // From then on the month and the reminders choice stay as they are.
    expect(refusedWith(fn () => switchFeesOn('2026-11-01')))->toBe('start_month|fees.start.frozen')
        ->and(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-12-01')
        ->and(app(Settings::class)->bool('fees.opening_arrears_reminders'))->toBeTrue();
});

it('refuses to seed over a head the school made under a template code, and keeps nothing', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    // Fees on round the start page (only a forced row can do it now: FeesReady wants the start month), and a head
    // made under the template's tuition code.
    SchoolModule::query()->create(['module_key' => 'fees', 'enabled_at' => now()]);
    app(SchoolModules::class)->forget();
    app(SaveFeeHead::class)->handle([
        'code' => 'TUI', 'name' => 'Tuition (ours)', 'basis' => 'plan', 'applies_to' => 'all',
        'income_account_id' => LedgerChart::account('4010')->id, 'concession_account_id' => LedgerChart::account('4100')->id,
    ]);

    expect(refusedWith(fn () => switchFeesOn()))->toBe('form|fees.start.template_clash')
        ->and(FeeHead::query()->pluck('code')->all())->toBe(['TUI'])
        ->and(FeeConcessionType::query()->count())->toBe(0)
        // The settings saved first in the same transaction went with it.
        ->and(app(Settings::class)->dateOrNull('fees.start_month'))->toBeNull();
});

it('lets fees be switched on only through the start page', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    // Books setup is complete, but no start month is set: the school admin's switch is refused, with a message.
    ActsInSchool::none();
    $admin = ActsInSchool::setupAdmin($a);
    expect(refusedWith(fn () => app(SwitchModule::class)->handle('fees', true)))->toBe('module|fees.start.not_started')
        ->and(feesAreOn())->toBeFalse();

    // Once the start page has run, the school admin's switches work as before.
    ActsInSchool::none();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Accountant));
    switchFeesOn();
    ActsInSchool::signedIn($a, $admin);
    app(SwitchModule::class)->handle('fees', false);
    app(SwitchModule::class)->handle('fees', true);
    expect(feesAreOn())->toBeTrue();
});
