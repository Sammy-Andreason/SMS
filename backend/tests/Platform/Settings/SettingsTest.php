<?php

declare(strict_types=1);

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\InvalidSettingValue;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Settings\SettingType;
use App\Platform\Settings\UnregisteredSetting;
use App\Platform\Tenancy\Models\School;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

afterEach(function (): void {
    ActsInSchool::none();
});

function saveSettingIn(School $school, string $key, mixed $value, ?string $reason = null): void
{
    inSchool($school, fn () => app(SaveSetting::class)->handle($key, $value, $reason));
}

it('reading an unregistered setting throws', function (): void {
    [$a] = twoSchools();

    expect(fn () => inSchool($a, fn () => app(Settings::class)->get('no.such.key')))->toThrow(UnregisteredSetting::class)
        ->and(fn () => inSchool($a, fn () => app(SaveSetting::class)->handle('no.such.key', 'x')))->toThrow(UnregisteredSetting::class);
});

it('returns the registered default until a value is saved', function (): void {
    $a = School::factory()->create(['name' => 'Pine Ridge Higher Secondary School']);

    // The computed default: the first 20 characters of the school's name; a plain default otherwise.
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('Pine Ridge Higher Se')
        ->and(inSchool($a, fn () => app(Settings::class)->get('school.address_lines')))->toBe([]);

    saveSettingIn($a, 'school.short_name', 'PRHSS');
    saveSettingIn($a, 'school.address_lines', ['Post Box 12', 'Thimphu']);

    // Read back in the same request (the memo is invalidated by the write) and from a fresh one.
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('PRHSS');
    app()->forgetScopedInstances();
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('PRHSS')
        ->and(inSchool($a, fn () => app(Settings::class)->get('school.address_lines')))->toBe(['Post Box 12', 'Thimphu']);

    // A second save updates the one row.
    saveSettingIn($a, 'school.short_name', 'PR School');
    expect(inSchool($a, fn () => SchoolSetting::query()->where('key', 'school.short_name')->count()))->toBe(1)
        ->and(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('PR School');
});

it('a setting change is audited', function (): void {
    [$a] = twoSchools();

    saveSettingIn($a, 'school.short_name', 'First');
    saveSettingIn($a, 'school.short_name', 'Second', 'The board renamed us');

    $row = inSchool($a, fn (): SchoolSetting => SchoolSetting::query()->where('key', 'school.short_name')->firstOrFail());
    $events = inSchool($a, fn (): array => auditTrail($row->id));

    expect(array_map(fn (AuditEvent $event): string => $event->action, $events))->toBe(['platform.school_setting.created', 'platform.school_setting.updated'])
        ->and($events[0]->after)->toMatchArray(['key' => 'school.short_name', 'value' => 'First'])
        ->and($events[1]->before)->toBe(['value' => 'First'])
        ->and($events[1]->after)->toBe(['value' => 'Second'])
        ->and($events[1]->reason)->toBe('The board renamed us');

    // Saving the same value again changes nothing and writes nothing.
    saveSettingIn($a, 'school.short_name', 'Second');
    expect(inSchool($a, fn (): array => auditTrail($row->id)))->toHaveCount(2);
});

it('refuses a value of the wrong type as a field error', function (string $key, mixed $value): void {
    [$a] = twoSchools();

    expect(refusedWith(fn () => saveSettingIn($a, $key, $value)))->toBe("{$key}|settings.invalid")
        ->and(inSchool($a, fn () => SchoolSetting::query()->count()))->toBe(0);
})->with([
    'an int for a string' => ['school.short_name', 12],
    'a string for a list' => ['school.address_lines', 'Thimphu'],
    'a map for a list' => ['school.address_lines', ['a' => 'Thimphu']],
    'a list of non-strings' => ['school.address_lines', [1, 2]],
    'a string past its rule' => ['school.short_name', str_repeat('x', 21)],
    'a blank string' => ['school.short_name', ''],
    'null' => ['school.short_name', null],
]);

it('checks every type, and refuses a manifest default of the wrong type', function (): void {
    $types = [
        'int' => [[3, true], ['3', false], [1.5, false]],
        'bool' => [[true, true], [1, false], ['true', false]],
        'string' => [['x', true], [1, false]],
        'date' => [['2026-03-01', true], ['2026-02-30', false], ['1 March', false]],
        'money' => [[1_400_000, true], [-1, false], [14000.5, false]],
        'list' => [[['a'], true], [[], true], [['a' => 'b'], false]],
    ];

    foreach ($types as $type => $cases) {
        foreach ($cases as [$value, $valid]) {
            expect(SettingType::from($type)->accepts($value))->toBe($valid, "{$type} ".json_encode($value));
        }
    }

    expect(fn () => ModuleManifest::fromArray([
        'key' => 'good', 'tier' => 'feature', 'provider' => GoodServiceProvider::class,
        'settings' => ['good.limit' => ['type' => 'int', 'default' => 'ten']],
    ]))->toThrow(InvalidSettingValue::class);

    // A module's keys start with its own key.
    expect(fn () => ModuleManifest::fromArray([
        'key' => 'good', 'tier' => 'feature', 'provider' => GoodServiceProvider::class,
        'settings' => ['other.limit' => ['type' => 'int', 'default' => 10]],
    ]))->toThrow(InvalidArgumentException::class);
});

it('reads a module\'s own registered setting', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();

    expect(inSchool($a, fn () => app(Settings::class)->bool('annex.ready')))->toBeFalse();
    saveSettingIn($a, 'annex.ready', true);
    expect(inSchool($a, fn () => app(Settings::class)->bool('annex.ready')))->toBeTrue();
});

it('keeps one school\'s settings from another', function (): void {
    [$a, $b] = twoSchools();
    $b->forceFill(['name' => 'Second School'])->save();

    saveSettingIn($a, 'school.short_name', 'School A');

    expect(inSchool($b, fn () => app(Settings::class)->string('school.short_name')))->toBe('Second School')
        ->and(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('School A')
        ->and(inSchool($b, fn () => SchoolSetting::query()->count()))->toBe(0);

    // Saving in B makes B's own row; A's is untouched.
    saveSettingIn($b, 'school.short_name', 'School B');
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('School A')
        ->and(inSchool($b, fn () => app(Settings::class)->string('school.short_name')))->toBe('School B');
});
