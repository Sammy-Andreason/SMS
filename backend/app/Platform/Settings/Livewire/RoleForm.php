<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Authorization\Actions\SaveSchoolRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\RoleRules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/settings/roles/create` and `/settings/roles/{role}/edit`: a role's name, description and permission ticks,
 * grouped by area (RoleRules::offered(); a switched-off module's are offered too, ruling R17). On the built-in school
 * admin the locked ticks show checked and fixed. While the ticks give one role both sides of a money check, a warning
 * names each pair; saving is still allowed. Saved through SaveSchoolRole, which checks everything again (an untick is
 * stored as false, never deleted), with the grants read at mount: a role changed meanwhile, by another admin or a
 * deploy's sync, is refused in words rather than overwritten. school.roles.manage, on mount and save.
 */
#[Layout('ui::layouts.school')]
class RoleForm extends Component
{
    use HandlesFieldErrors, RequiresPermission, SettingsTabs;

    #[Locked]
    public ?string $recordId = null;

    public string $name = '';

    public string $description = '';

    /** @var list<string>|null the role's grants as read at mount, so a save over someone else's change is refused */
    #[Locked]
    public ?array $held = null;

    /** @var list<string> the ticks, bound live so the money warning follows them */
    public array $permissions = [];

    public function mount(?SchoolRole $role = null): void
    {
        $this->requirePermission(PermissionRegistry::ROLES_MANAGE);

        if ($role?->exists) {
            $this->recordId = $role->id;
            $this->name = $role->name;
            $this->description = $role->description ?? '';
            // Stored grants back as ticks, so an unchanged save sends nothing the Action refuses.
            $this->permissions = app(RoleRules::class)->ticksOf($role);
            $this->held = $role->grantedKeys();
        }
    }

    public function save(): void
    {
        $this->requirePermission(PermissionRegistry::ROLES_MANAGE);

        $role = null;
        if ($this->recordId !== null) {
            $role = SchoolRole::query()->find($this->recordId);
            if ($role === null) {
                $this->resetErrorBag();
                $this->addError('formError', __('settings.roles.gone'));

                return;
            }
        }

        $saved = $this->handleFieldErrors(
            fn (): SchoolRole => app(SaveSchoolRole::class)->handle(['name' => $this->name, 'description' => $this->description, 'permissions' => $this->permissions, ...($this->held === null ? [] : ['held' => $this->held])], $role),
            // One message for the ticks, above the submit bar, not one under every group.
            fields: ['permissions' => 'formError'],
        );

        if ($saved !== null) {
            $this->finishSave(__('settings.roles.saved', ['name' => $saved->name]), 'platform.settings.roles');
        }
    }

    public function render(): View
    {
        $rules = app(RoleRules::class);
        $role = ($this->recordId === null ? null : SchoolRole::query()->find($this->recordId)) ?? new SchoolRole;
        $labels = app(PermissionRegistry::class)->permissions();
        $label = fn (string $key): string => (string) __($labels[$key] ?? $key);

        $groups = [];
        foreach ($rules->offered($role) as $group => $ticks) {
            $options = [];
            foreach ($ticks as $tick) {
                $options[$tick] = (string) __($rules->labelKey($tick));
            }
            // Each group's label is `settings.roles.group.<key>` (RolesScreenTest checks every module has one).
            $groups[$group] = ['label' => (string) __("settings.roles.group.{$group}"), 'options' => $options];
        }

        // The ticks as sent may be anything: only strings reach the rules (which drop what is not offered).
        $ticked = array_values(array_filter($this->permissions, is_string(...)));
        $pairs = array_map(
            fn (array $pair): string => (string) __('settings.roles.money_warning_pair', ['maker' => $label($pair['maker']), 'approver' => $label($pair['approver'])]),
            $rules->moneyPairsHeld($rules->normalise($role, $ticked)),
        );

        $title = $this->recordId === null ? __('settings.roles.add') : __('settings.roles.edit', ['name' => $role->exists ? $role->name : $this->name]);

        return view('settings::livewire.role-form', [
            'title' => $title,
            'groups' => $groups,
            'locked' => $rules->locked($role),
            'pairs' => $pairs,
            'tabs' => $this->settingsTabs(),
            'backUrl' => route('platform.settings.roles', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }
}
