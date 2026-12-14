<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Livewire;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\AttendanceSetting;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings as SchoolSettings;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/attendance/settings`: the attendance settings (B7; attendance.settings.manage, the principal's and the school
 * admin's, checked on every request): whether facilitators take period attendance, the review window in school days
 * (1 to 60) and the absence alert window in hours (1 to 12). Saved together through SaveSetting::many, which checks
 * each setting's rules, audits the change and keeps all or none; only the settings changed from what the page loaded
 * are sent, so a form left open does not undo another holder's change. A refused value shows under its field.
 */
#[Layout('ui::layouts.school')]
class Settings extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** Each setting's key => the property its field binds. */
    public const array FIELDS = [
        AttendanceSetting::PERIOD_ATTENDANCE => 'periodAttendance',
        AttendanceSetting::REVIEW_WINDOW => 'reviewWindow',
        AttendanceSetting::ALERT_WITHIN_HOURS => 'alertHours',
    ];

    public bool $periodAttendance = true;

    public string $reviewWindow = '';

    public string $alertHours = '';

    /**
     * Each setting's value when the page loaded (or last saved), typed as stored.
     *
     * @var array<string, mixed> setting key => value
     */
    #[Locked]
    public array $loaded = [];

    public function boot(): void
    {
        $this->requirePermission(AttendancePermission::SETTINGS_MANAGE);
    }

    public function mount(): void
    {
        $this->load();
    }

    public function save(): void
    {
        $this->requirePermission(AttendancePermission::SETTINGS_MANAGE);

        $typed = [
            AttendanceSetting::PERIOD_ATTENDANCE => $this->periodAttendance,
            AttendanceSetting::REVIEW_WINDOW => self::int($this->reviewWindow),
            AttendanceSetting::ALERT_WITHIN_HOURS => self::int($this->alertHours),
        ];
        $changed = array_filter($typed, fn (mixed $value, string $key): bool => $value !== ($this->loaded[$key] ?? null), ARRAY_FILTER_USE_BOTH);

        if ($this->attempt(function () use ($changed): void {
            if ($changed !== []) {
                app(SaveSetting::class)->many($changed);
            }
        }, fields: self::FIELDS)) {
            $this->load();
            $this->showSaved(__('attendance.settings.saved'));
        }
    }

    public function render(): View
    {
        return view('attendance::livewire.settings')->title(__('attendance.settings.title'));
    }

    /** The fields and $loaded from the values in force. */
    private function load(): void
    {
        $settings = app(SchoolSettings::class);
        foreach (array_keys(self::FIELDS) as $key) {
            $this->loaded[$key] = $settings->get($key);
        }
        $this->periodAttendance = $settings->bool(AttendanceSetting::PERIOD_ATTENDANCE);
        $this->reviewWindow = (string) $settings->int(AttendanceSetting::REVIEW_WINDOW);
        $this->alertHours = (string) $settings->int(AttendanceSetting::ALERT_WITHIN_HOURS);
    }

    /** $value as a whole number when it is only digits (spaces around it trimmed); as typed otherwise, for the setting's rules to refuse. */
    private static function int(string $value): int|string
    {
        return preg_match('/^\d{1,9}$/', trim($value)) === 1 ? (int) trim($value) : $value;
    }
}
