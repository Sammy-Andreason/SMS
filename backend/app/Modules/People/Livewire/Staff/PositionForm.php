<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Staff;

use App\Modules\People\Actions\ChangeStaffPosition;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffPosition;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/staff/{staff}/position`: a staff member's position from a date (ChangeStaffPosition, P3). Starts from the position
 * in force and the school's today; a change dated a day that already has one replaces that day's (T8). Back to the
 * staff page on save.
 */
#[Layout('ui::layouts.school')]
class PositionForm extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $recordId = '';

    public string $title = '';

    public string $department = '';

    public string $effectiveFrom = '';

    /** This request's staff row (not state). */
    private ?Staff $loaded = null;

    public function mount(Staff $staff): void
    {
        $this->requirePermission('people.staff.manage');
        $this->recordId = $staff->id;
        $this->loaded = $staff;

        $current = $staff->currentPosition();
        $this->title = $current->title ?? '';
        $this->department = $current->department ?? '';
        $this->effectiveFrom = app(SchoolClock::class)->today()->toDateString();
    }

    public function save(): void
    {
        $this->requirePermission('people.staff.manage');
        $staff = $this->record();

        $saved = $this->handleFieldErrors(fn (): StaffPosition => app(ChangeStaffPosition::class)->handle($staff, [
            'title' => $this->title,
            'department' => $this->department,
            'effective_from' => $this->effectiveFrom,
        ]));

        if ($saved !== null) {
            $this->finishSave(__('people.staff.position.saved', ['name' => $staff->name]), 'people.staff.show', ['staff' => $staff]);
        }
    }

    private function record(): Staff
    {
        return $this->loaded ??= Staff::query()->whereKey($this->recordId)->firstOrFail();
    }

    public function render(): View
    {
        $staff = $this->record();
        $title = __('people.staff.position.change_for', ['name' => $staff->name]);

        return view('people::livewire.staff-position-form', [
            'heading' => $title,
            'backUrl' => route('people.staff.show', ['school' => app(CurrentSchool::class)->require(), 'staff' => $staff]),
        ])->title($title);
    }
}
