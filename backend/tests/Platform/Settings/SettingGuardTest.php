<?php

declare(strict_types=1);

use App\Platform\Http\FieldError;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;
use Tests\Fixtures\Settings\FixtureSettingGuard;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

/*
 * A module's setting guard (pilot plan B1.2, N2): manifest key `settingGuards`, called by SaveSetting::many() under the
 * settings lock with the module's changed values, before anything is written. The fixture module `guarded` keeps
 * `guarded.low` below `guarded.high`; the voucher fixture module's `voucher.approval_limit` has no guard.
 */

beforeEach(function (): void {
    Fixtures::enableApprovals();
    Fixtures::enableSettingGuard();
});

afterEach(function (): void {
    ActsInSchool::none();
    Fixtures::disable();
});

/** Whether another session could take $school's settings lock now (a lock it takes ends with its statement). */
function sgLockFree(School $school): bool
{
    $row = DB::connection('pgsql_owner')->selectOne('select pg_try_advisory_xact_lock(hashtext(?)) as free', ['school_settings:'.$school->id]);

    return is_object($row) && ($row->free ?? null) === true;
}

/**
 * @param  list<string>  $keys
 * @return array<array-key, mixed> key => stored value, of $keys in the current school
 */
function sgStored(array $keys): array
{
    return SchoolSetting::query()->whereIn('key', $keys)->pluck('value', 'key')->all();
}

it('calls a module\'s guard with only that module\'s changed values, under the settings lock, before anything is written', function (): void {
    [$a] = twoSchools();
    ActsInSchool::as($a);
    // Stored before, by nobody's save (so the test's session holds no settings lock yet).
    SchoolSetting::query()->create(['key' => 'guarded.low', 'value' => 3]);
    expect(sgLockFree($a))->toBeTrue();

    app(SaveSetting::class)->many(['guarded.low' => 4, 'voucher.approval_limit' => 5_000_00]);

    expect(FixtureSettingGuard::$calls)->toBe([[
        'values' => ['guarded.low' => 4],
        'lockFree' => false,
        'stored' => ['guarded.low' => 3],
    ]])->and(sgStored(['guarded.low', 'voucher.approval_limit']))->toBe(['guarded.low' => 4, 'voucher.approval_limit' => 5_000_00]);

    // A save that changes none of the module's settings does not call it: another module's alone, or its own unchanged.
    FixtureSettingGuard::$calls = [];
    app(SaveSetting::class)->many(['voucher.approval_limit' => 6_000_00]);
    app(SaveSetting::class)->many(['guarded.low' => 4, 'voucher.approval_limit' => 6_000_00]);
    expect(FixtureSettingGuard::$calls)->toBe([]);

    // Both of its settings changed: handed both, and reads neither from the store.
    app(SaveSetting::class)->handle('guarded.high', 20);
    app(SaveSetting::class)->many(['guarded.low' => 15, 'guarded.high' => 30]);
    expect(array_column(FixtureSettingGuard::$calls, 'values'))->toBe([['guarded.high' => 20], ['guarded.low' => 15, 'guarded.high' => 30]]);
});

it('saves nothing of a batch when a guard refuses one key', function (): void {
    [$a] = twoSchools();
    ActsInSchool::as($a);

    expect(fn () => app(SaveSetting::class)->many(['voucher.approval_limit' => 5_000_00, 'guarded.low' => 10]))
        ->toThrow(fn (FieldError $e) => expect([$e->field, $e->messageKey])->toBe(['guarded.low', 'fixture.guarded.out_of_order']))
        ->and(sgStored(['guarded.low', 'voucher.approval_limit']))->toBe([]);

    // The guard reads the value it was not handed as stored: high moved alone below the low stored now.
    app(SaveSetting::class)->handle('guarded.low', 5);
    expect(fn () => app(SaveSetting::class)->many(['guarded.high' => 5, 'voucher.approval_limit' => 5_000_00]))
        ->toThrow(fn (FieldError $e) => expect($e->field)->toBe('guarded.high'))
        ->and(sgStored(['guarded.low', 'guarded.high', 'voucher.approval_limit']))->toBe(['guarded.low' => 5]);
});

it('refuses a manifest whose settingGuards names a class that is no SettingGuard', function (): void {
    ModuleManifest::fromArray([...Fixtures::GUARDED_MANIFEST, 'settingGuards' => [GoodServiceProvider::class]]);
})->throws(InvalidArgumentException::class, 'setting guard');

it('refuses settingGuards that is not a list of class names', function (mixed $guards): void {
    ModuleManifest::fromArray([...Fixtures::GUARDED_MANIFEST, 'settingGuards' => $guards]);
})->with([
    'a string' => [FixtureSettingGuard::class],
    'a map' => [['guard' => FixtureSettingGuard::class]],
    'no class' => [['No\\Such\\Guard']],
])->throws(InvalidArgumentException::class);

it('reads a manifest\'s settingGuards, none by default', function (): void {
    expect(ModuleManifest::fromArray(Fixtures::GUARDED_MANIFEST)->settingGuards)->toBe([FixtureSettingGuard::class])
        ->and(ModuleManifest::fromArray(Fixtures::VOUCHERS_MANIFEST)->settingGuards)->toBe([]);
});
