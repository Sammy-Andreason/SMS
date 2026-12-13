<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Livewire\Reports;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Queries\AttendanceReports;
use App\Modules\Attendance\Queries\ReportAccess;
use App\Modules\Attendance\Queries\ReportPeriod;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section as SchoolSection;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/attendance/reports/sections/{section}`: one section's attendance over a day, a month (the default, this month),
 * an academic year or a range (B6): each student's school days placed there, present, absent, on leave, left early,
 * the percentage present and the days without a roll call, and the class percentage (S45). Needs
 * attendance.reports.view_own and a section the caller may see (ReportAccess), both checked on every request; another
 * section is not found.
 */
#[Layout('ui::layouts.school')]
class Section extends Component
{
    use RequiresPermission;

    #[Locked]
    public string $sectionId = '';

    public string $kind = ReportPeriod::MONTH;

    public string $date = '';

    public string $month = '';

    public string $academicYear = '';

    public string $from = '';

    public string $to = '';

    public function boot(): void
    {
        $this->requirePermission(AttendancePermission::REPORTS_VIEW_OWN);
    }

    public function mount(SchoolSection $section, SchoolClock $clock): void
    {
        $this->sectionId = $section->id;
        $today = $clock->today();
        $this->date = $today->toDateString();
        $this->month = $today->format('Y-m');
        $this->from = $today->startOfMonth()->toDateString();
        $this->to = $today->toDateString();
        $this->academicYear = $section->academic_year_id;
    }

    public function render(ReportAccess $access, AttendanceReports $reports, SchoolClock $clock): View
    {
        $section = SchoolSection::query()->with('schoolClass')->find($this->sectionId);
        if ($section === null || ! $access->maySeeSection(AccessContext::current() ?? abort(403), $section)) {
            abort(404);
        }

        $this->resetErrorBag();
        $report = null;
        $period = null;
        try {
            $period = ReportPeriod::parse([
                'period' => $this->kind, 'date' => $this->date, 'month' => $this->month,
                'academic_year_id' => $this->academicYear, 'from' => $this->from, 'to' => $this->to,
            ], $clock->today());
            $report = $reports->section($section, $period);
        } catch (ValidationException $e) {
            $errors = $e->validator->errors();
            foreach ($errors->keys() as $field) {
                $this->addError(['period' => 'kind', 'academic_year_id' => 'academicYear'][$field] ?? $field, $errors->first($field));
            }
        }

        return view('attendance::livewire.reports.section', [
            'label' => $section->label(),
            'backUrl' => route('attendance.reports', ['school' => app(CurrentSchool::class)->require()]),
            'kinds' => [
                ReportPeriod::DAY => __('attendance.reports.kind.day'),
                ReportPeriod::MONTH => __('attendance.reports.kind.month'),
                ReportPeriod::YEAR => __('attendance.reports.kind.year'),
                ReportPeriod::RANGE => __('attendance.reports.kind.range'),
            ],
            'years' => AcademicYear::pickerOptions(),
            'period' => $period,
            'report' => $report,
        ])->title($section->label().' · '.__('attendance.reports.title'));
    }
}
