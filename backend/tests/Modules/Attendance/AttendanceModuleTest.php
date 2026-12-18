<?php

declare(strict_types=1);

use App\Modules\Attendance\AttendancePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Http\ProblemCodes;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\SettingDefinitions;
use App\Platform\Settings\Settings;
use App\Platform\Settings\SettingType;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Route;

/** @return array<array-key, mixed> lang/en.json */
function attendanceStrings(): array
{
    $json = json_decode((string) file_get_contents(lang_path('en.json')), true);

    return is_array($json) ? $json : [];
}

it('declares attendance and discipline as feature modules with no switch', function (): void {
    $modules = app(ModuleList::class);

    // Attendance also reads Leave, for whether a class facilitator is away (part 2 D2, T2).
    foreach (['attendance' => ['school', 'people', 'leave'], 'discipline' => ['school', 'people']] as $key => $dependsOn) {
        $manifest = $modules->manifest($key);
        expect($manifest)->toBeInstanceOf(ModuleManifest::class)
            ->and($manifest?->tier)->toBe(ModuleManifest::TIER_FEATURE)
            ->and($manifest?->isSwitchable())->toBeFalse()
            ->and($manifest?->dependsOn)->toBe($dependsOn);
    }

    // Always on in any school, never on the module switch.
    inSchool(School::factory()->create(), function (): void {
        expect(app(SchoolModules::class)->isOn('attendance'))->toBeTrue()
            ->and(app(SchoolModules::class)->isOn('discipline'))->toBeTrue();
    });
    $switchable = array_map(fn (ModuleManifest $manifest): string => $manifest->key, $modules->switchable());
    expect($switchable)->not->toContain('attendance', 'discipline');

    // The core tier is still exactly People and School.
    $core = array_values(array_map(fn (ModuleManifest $m): string => $m->key, array_filter($modules->all, fn (ModuleManifest $m): bool => $m->tier === ModuleManifest::TIER_CORE)));
    sort($core);
    expect($core)->toBe(['people', 'school']);
});

it('gives no attendance or discipline route the module middleware', function (): void {
    $switched = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $module = $route->getMetadata('module');
        $runsModule = array_filter($route->gatherMiddleware(), fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'module:'));
        if (in_array($module, ['attendance', 'discipline'], true) && $runsModule !== []) {
            $switched[] = $route->uri();
        }
    }

    expect($switched)->toBe([]);
});

it('registers the three attendance settings with their defaults, rules and permission', function (): void {
    $definitions = app(SettingDefinitions::class);

    $period = $definitions->get('attendance.period_attendance');
    $window = $definitions->get('attendance.review_window_school_days');
    $alert = $definitions->get('attendance.alert_within_hours');

    expect($period->type)->toBe(SettingType::Bool)
        ->and($window->type)->toBe(SettingType::Int)
        ->and($alert->type)->toBe(SettingType::Int)
        ->and($period->permissions)->toBe([AttendancePermission::SETTINGS_MANAGE])
        ->and($window->permissions)->toBe([AttendancePermission::SETTINGS_MANAGE])
        ->and($alert->permissions)->toBe([AttendancePermission::SETTINGS_MANAGE])
        ->and($window->accepts(1))->toBeTrue()->and($window->accepts(60))->toBeTrue()
        ->and($window->accepts(0))->toBeFalse()->and($window->accepts(61))->toBeFalse()
        ->and($alert->accepts(1))->toBeTrue()->and($alert->accepts(12))->toBeTrue()
        ->and($alert->accepts(0))->toBeFalse()->and($alert->accepts(13))->toBeFalse();

    inSchool(School::factory()->create(), function (): void {
        expect(app(Settings::class)->bool('attendance.period_attendance'))->toBeTrue()
            ->and(app(Settings::class)->int('attendance.review_window_school_days'))->toBe(7)
            ->and(app(Settings::class)->int('attendance.alert_within_hours'))->toBe(4);
    });
});

it('labels every new permission, problem code and setting in lang/en.json', function (): void {
    $strings = attendanceStrings();
    $labelled = fn (string $key): bool => is_string($strings[$key] ?? null) && $strings[$key] !== '' && $strings[$key] !== $key;

    $permissions = [
        ...array_keys(app(ModuleList::class)->manifest('attendance')->permissions ?? []),
        ...array_keys(app(ModuleList::class)->manifest('discipline')->permissions ?? []),
        PermissionRegistry::INBOX_VIEW,
    ];
    expect($permissions)->toHaveCount(19);
    foreach ($permissions as $permission) {
        expect($labelled(app(PermissionRegistry::class)->permissions()[$permission]))->toBeTrue("no label for {$permission}");
    }

    $codes = [
        'request.idempotency_key_missing', 'request.idempotency_key_reused', 'attendance.period_attendance_off', 'attendance.held_event_decided',
        'child_leave.start_in_past', 'child_leave.too_far_ahead', 'child_leave.no_school_day', 'child_leave.overlaps', 'child_leave.note_required',
        'child_leave.not_waiting', 'child_leave.not_yours_to_answer', 'discipline.day_not_allowed', 'discipline.already_acknowledged',
        'discipline.withdrawn', 'discipline.not_yours',
    ];
    expect(ProblemCodes::ALL)->toContain(...$codes);
    foreach ($codes as $code) {
        expect($labelled($code))->toBeTrue("no detail for {$code}");
    }

    foreach (['attendance.period_attendance', 'attendance.review_window_school_days', 'attendance.alert_within_hours'] as $setting) {
        expect($labelled("settings.attendance.label.{$setting}"))->toBeTrue("no label for {$setting}");
    }

    expect($strings['settings.roles.group.attendance'] ?? null)->toBe('Attendance')
        ->and($strings['settings.roles.group.discipline'] ?? null)->toBe('Discipline')
        ->and($strings['attendance.notice.absent.title'] ?? null)->toBe(':name is absent today')
        ->and($strings['attendance.notice.absent.body'] ?? null)->toBe(':name was marked absent at roll call in :section, :date. If this is wrong, call the school office.')
        ->and($strings['attendance.notice.absent.subject'] ?? null)->toBe('Absence at roll call');

    // Each notification type has a title and a body line, and an email subject when it emails (S14: no child named).
    foreach (['attendance', 'discipline'] as $module) {
        foreach (app(ModuleList::class)->manifest($module)->notifications ?? [] as $type => $definition) {
            $base = $module.'.notice.'.substr($type, strlen($module) + 1);
            expect($labelled("{$base}.title"))->toBeTrue("no title for {$type}")
                ->and($labelled("{$base}.body"))->toBeTrue("no body for {$type}");
            if (in_array('email', $definition['channels'], true)) {
                expect($labelled("{$base}.subject"))->toBeTrue("no subject for {$type}")
                    ->and($strings["{$base}.subject"])->not->toContain(':');
            }
        }
    }
});
