<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Livewire\Reports;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Queries\AttendanceReports;
use App\Modules\Attendance\Queries\ReportAccess;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/attendance/reports`: the attendance reports (B6), for staff who see sections (attendance.reports.view_own,
 * checked on every request). Two tabs: the sections the caller may see this year, each opening its report
 * (Reports\Section); and today's absentees of those sections. Whom the caller sees is ReportAccess's: every section
 * with attendance.reports.view_all, else their own.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission;

    public const array TABS = ['sections', 'absent'];

    #[Url]
    public string $tab = 'sections';

    public function boot(): void
    {
        $this->requirePermission(AttendancePermission::REPORTS_VIEW_OWN);
    }

    public function render(ReportAccess $access, AttendanceReports $reports): View
    {
        $caller = AccessContext::current() ?? abort(403);
        $tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'sections';
        $school = app(CurrentSchool::class)->require();
        $visible = $access->sectionIds($caller);

        $sections = [];
        $absent = [];
        if ($tab === 'sections') {
            $query = Section::query()->with('schoolClass')
                ->whereHas('academicYear', fn (Builder $year): Builder => $year->where('status', AcademicYearStatus::Current))
                ->inClassOrder();
            foreach (($visible === null ? $query : $query->whereKey($visible))->get() as $section) {
                $sections[] = ['label' => $section->label(), 'url' => route('attendance.reports.section', ['school' => $school, 'section' => $section->id])];
            }
        } else {
            foreach ($access->absentToday($caller, $reports) as $row) {
                $absent[] = [...$row, 'status' => __('attendance.mark_status.'.(MarkStatus::tryFrom($row['status']) ?? MarkStatus::Absent)->value)];
            }
        }

        return view('attendance::livewire.reports.index', [
            'current' => $tab,
            'sections' => $sections,
            'absent' => $absent,
        ])->title(__('attendance.reports.title'));
    }
}
