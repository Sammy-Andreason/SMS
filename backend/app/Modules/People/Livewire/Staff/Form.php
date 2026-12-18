<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Staff;

use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\EmploymentType;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/staff/create` and `/staff/{staff}/edit`: a staff member's name, number, contacts and roles (SaveStaff; the
 * last-admin rule shows under roles; removing your own admin role asks first, O19; saving with no role at all asks
 * first too, browser test M13), and their profile (P2): the
 * employment type (optional, T6), the joining date (browser test I1), the contract and probation end dates, the qualifications
 * and whether they work during student breaks (design 2026-12-18). Whatever the contacts
 * match elsewhere, this screen answers the same way: it never says whether the person already has a login.
 *
 * The CID is shown and sent only for people.staff.private holders (T5): for anyone else it is never component state
 * and never sent, so their save leaves it as it is.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public ?string $recordId = null;

    public string $name = '';

    public string $staffNo = '';

    public string $email = '';

    public string $phone = '';

    /** Filled and sent only for people.staff.private holders. */
    public string $cid = '';

    public string $employmentType = '';

    /** The day they joined (browser test I1): leave grants and the staff board count from it. */
    public string $joinedOn = '';

    public string $contractEndsOn = '';

    public string $probationEndsOn = '';

    public string $qualifications = '';

    /**
     * Works during student breaks: '1' yes, '0' no. Empty only while adding, where it means "by their roles" (no for
     * a facilitator, yes for anyone else: SaveStaff's default), so the form never overrules a default it cannot know
     * before the roles are ticked.
     */
    public string $worksDuringBreaks = '';

    /** @var list<string> the ids of the school's roles held (checked by the Action), so a custom role survives a save */
    public array $roles = [];

    /**
     * Whether the CID was read into the form at mount (people.staff.private then). Only then is it shown and sent, and
     * only while the permission still holds: a form opened without it never clears the stored CID (phase review M9).
     */
    #[Locked]
    public bool $cidLoaded = false;

    /** The "you are removing your own admin role" question is open (owner decision O19). Set only by save(). */
    #[Locked]
    public bool $confirmingOwnRole = false;

    /** The "save with no role?" question is open (browser test M13). Set only by save(). */
    #[Locked]
    public bool $confirmingNoRole = false;

    public function mount(?Staff $staff = null): void
    {
        $this->requirePermission('people.staff.manage');
        $this->cidLoaded = $this->may('people.staff.private');

        if ($staff?->exists) {
            $this->recordId = $staff->id;
            $this->name = $staff->name;
            $this->staffNo = $staff->staff_no ?? '';
            $this->email = $staff->email ?? '';
            $this->phone = $staff->phone ?? '';
            $this->cid = $this->cidLoaded ? ($staff->cid ?? '') : '';
            $this->employmentType = $staff->employment_type->value ?? '';
            $this->joinedOn = $staff->joined_on?->toDateString() ?? '';
            $this->contractEndsOn = $staff->contract_ends_on?->toDateString() ?? '';
            $this->probationEndsOn = $staff->probation_ends_on?->toDateString() ?? '';
            $this->qualifications = $staff->qualifications ?? '';
            $this->worksDuringBreaks = $staff->works_during_breaks ? '1' : '0';
            // Read fresh, by id: a custom role the form sends back is kept by the save.
            /** @var list<string> $held */
            $held = $staff->roles()->pluck('role_id')->all();
            $this->roles = $held;
        }
    }

    /**
     * Saves, unless the signed-in admin is taking the school admin role off their own record: that waits for
     * confirmSave() behind a warning (O19). The last-admin rule is the Action's and is unchanged.
     */
    public function save(): void
    {
        $this->requirePermission('people.staff.manage');

        if ($this->removesOwnAdminRole()) {
            $this->confirmingOwnRole = true;

            return;
        }

        if ($this->roles === []) {
            $this->confirmingNoRole = true;

            return;
        }

        $this->persist();
    }

    public function confirmSave(): void
    {
        $this->requirePermission('people.staff.manage');
        $this->confirmingOwnRole = false;

        $this->persist();
    }

    /** The "save with no role?" question's confirm; with no question open it does nothing. */
    public function confirmNoRole(): void
    {
        $this->requirePermission('people.staff.manage');
        if (! $this->confirmingNoRole) {
            return;
        }
        $this->confirmingNoRole = false;

        $this->persist();
    }

    public function cancelSave(): void
    {
        $this->confirmingOwnRole = false;
        $this->confirmingNoRole = false;
    }

    /** Whether the CID field is the form's to show and send now: loaded at mount, and the permission still held. */
    private function sendsCid(): bool
    {
        return $this->cidLoaded && $this->may('people.staff.private');
    }

    private function persist(): void
    {
        $staff = $this->recordId === null ? null : Staff::query()->whereKey($this->recordId)->firstOrFail();
        $leaving = $this->removesOwnAdminRole();

        $data = [
            'name' => $this->name,
            'staff_no' => $this->staffNo,
            'email' => $this->email,
            'phone' => $this->phone,
            'employment_type' => $this->employmentType,
            'joined_on' => $this->joinedOn,
            'contract_ends_on' => $this->contractEndsOn,
            'probation_ends_on' => $this->probationEndsOn,
            'qualifications' => $this->qualifications,
            'works_during_breaks' => $this->worksDuringBreaks,
            'roles' => $this->roles,
        ];
        if ($this->sendsCid()) {
            $data['cid'] = $this->cid;
        }

        $saved = $this->handleFieldErrors(fn (): Staff => app(SaveStaff::class)->handle($data, $staff));

        if ($saved === null) {
            return;
        }

        // Without the admin role the staff screens are closed to them: on to the school chooser, not a 403.
        $leaving
            ? $this->redirectRoute('schools')
            : $this->finishSave(__('people.staff.saved', ['name' => $saved->name]), 'people.staff');
    }

    /** Whether this save takes the built-in school admin role off the signed-in user's own record, as stored. */
    private function removesOwnAdminRole(): bool
    {
        if ($this->recordId === null || $this->recordId !== $this->ownStaffId()) {
            return false;
        }

        $admin = app(SchoolRoles::class)->builtIn(Role::SchoolAdmin)->id;

        return ! in_array($admin, $this->roles, true)
            && StaffRole::query()->where('staff_id', $this->recordId)->where('role_id', $admin)->exists();
    }

    public function render(): View
    {
        // The school's roles by their current names, which are the school's own text (escaped by the view).
        $roles = app(SchoolRoles::class)->all()->mapWithKeys(fn (SchoolRole $role): array => [$role->id => $role->name])->all();

        $title = $this->recordId === null ? __('people.staff.add') : __('people.staff.edit', ['name' => $this->name]);

        return view('people::livewire.staff-form', [
            'title' => $title,
            'roleOptions' => $roles,
            'employmentTypes' => EmploymentType::options(),
            'breakOptions' => ['1' => (string) __('people.staff.works_during_breaks.yes'), '0' => (string) __('people.staff.works_during_breaks.no')],
            'showCid' => $this->sendsCid(),
            'backUrl' => route('people.staff', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }
}
