<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Staff;

use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/staff/create` and `/staff/{staff}/edit`: a staff member's name, number, contacts and roles (SaveStaff; the
 * last-admin rule shows under roles). Whatever the contacts match elsewhere, this screen answers the same way:
 * it never says whether the person already has a login.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    private const array FIELDS = ['staff_no' => 'staffNo'];

    #[Locked]
    public ?string $recordId = null;

    public string $name = '';

    public string $staffNo = '';

    public string $email = '';

    public string $phone = '';

    /** @var list<string> role values (checked by the Action) */
    public array $roles = [];

    public function mount(?Staff $staff = null): void
    {
        $this->requirePermission('people.staff.manage');

        if ($staff?->exists) {
            $this->recordId = $staff->id;
            $this->name = $staff->name;
            $this->staffNo = $staff->staff_no ?? '';
            $this->email = $staff->email ?? '';
            $this->phone = $staff->phone ?? '';
            $this->roles = array_values(array_map(
                fn (Role $role): string => $role->value,
                array_filter(Role::staff(), fn (Role $role): bool => $staff->roles->contains('role', $role)),
            ));
        }
    }

    public function save(): void
    {
        $this->requirePermission('people.staff.manage');
        $staff = $this->recordId === null ? null : Staff::query()->whereKey($this->recordId)->firstOrFail();

        $saved = $this->handleFieldErrors(fn (): Staff => app(SaveStaff::class)->handle([
            'name' => $this->name,
            'staff_no' => $this->staffNo,
            'email' => $this->email,
            'phone' => $this->phone,
            'roles' => $this->roles,
        ], $staff), '', self::FIELDS);

        if ($saved !== null) {
            session()->flash('status', __('people.staff.saved', ['name' => $saved->name]));
            $this->redirectRoute('people.staff', ['school' => app(CurrentSchool::class)->require()]);
        }
    }

    public function render(): View
    {
        $roles = [];
        foreach (Role::staff() as $role) {
            $roles[$role->value] = __('role.'.$role->value);
        }

        return view('people::livewire.staff-form', [
            'title' => $this->recordId === null ? __('people.staff.add') : __('people.staff.edit', ['name' => $this->name]),
            'roleOptions' => $roles,
            'backUrl' => route('people.staff', ['school' => app(CurrentSchool::class)->require()]),
        ]);
    }
}
