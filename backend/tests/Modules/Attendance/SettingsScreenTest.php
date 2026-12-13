<?php

declare(strict_types=1);

use App\Modules\Attendance\Livewire\Settings as SettingsScreen;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceSync as S;

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * The three attendance settings as $school reads them.
 *
 * @return array{0: bool, 1: int, 2: int}
 */
function attendanceSettings(School $school): array
{
    return inSchool($school, fn (): array => [
        app(Settings::class)->bool('attendance.period_attendance'),
        app(Settings::class)->int('attendance.review_window_school_days'),
        app(Settings::class)->int('attendance.alert_within_hours'),
    ]);
}

it('saves the three attendance settings and refuses out-of-range values', function (): void {
    $f = S::school();
    $slug = $f['school']->slug;
    Auth::forgetGuards();
    http()->actingAs($f['deki'], 'web')->get("/s/{$slug}/attendance/settings")->assertOk()
        ->assertSee(__('settings.attendance.label.attendance.review_window_school_days'));
    http()->actingAs($f['karma'], 'web')->get("/s/{$slug}/attendance/settings")->assertForbidden();

    ActsInSchool::signedIn($f['school'], $f['deki']);
    $screen = Livewire::test(SettingsScreen::class)
        ->assertSet('periodAttendance', true)->assertSet('reviewWindow', '7')->assertSet('alertHours', '4');

    $screen->set('periodAttendance', false)->set('reviewWindow', '10')->set('alertHours', ' 6 ')->call('save')
        ->assertSee(__('attendance.settings.saved'))->assertHasNoErrors();
    expect(attendanceSettings($f['school']))->toBe([false, 10, 6]);

    // Out of range or not a number: refused under the field, nothing saved.
    foreach ([['reviewWindow', '0'], ['reviewWindow', '61'], ['alertHours', '13'], ['alertHours', '0'], ['alertHours', 'four'], ['reviewWindow', '']] as [$field, $value]) {
        Livewire::test(SettingsScreen::class)->set('periodAttendance', true)->set($field, $value)->call('save')->assertHasErrors($field);
        expect(attendanceSettings($f['school']))->toBe([false, 10, 6]);
    }

    // The edges are allowed.
    Livewire::test(SettingsScreen::class)->set('reviewWindow', '60')->set('alertHours', '1')->call('save')->assertHasNoErrors();
    expect(attendanceSettings($f['school']))->toBe([false, 60, 1]);

    // A facilitator is refused on mount, and on a save of a screen the principal opened.
    $opened = Livewire::test(SettingsScreen::class)->set('alertHours', '2');
    ActsInSchool::signedIn($f['school'], $f['karma']);
    Livewire::test(SettingsScreen::class)->assertForbidden();
    $opened->call('save')->assertForbidden();
    expect(attendanceSettings($f['school']))->toBe([false, 60, 1]);
});
