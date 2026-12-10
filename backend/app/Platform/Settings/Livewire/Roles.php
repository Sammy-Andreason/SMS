<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Authorization\Actions\DeleteSchoolRole;
use App\Platform\Authorization\Contracts\RoleHolders;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\TableView;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/settings/roles`: the school's staff roles, the built-in ones first in Role order, then the school's own by name,
 * each with how many active staff hold it. A custom role can be deleted (DeleteSchoolRole refuses one anyone holds,
 * in words). The route needs school.roles.manage, the school admin's alone; so does the delete, checked by the kit on
 * every call.
 *
 * The list is one page (perPage), arranged in PHP: no NOT NULL column gives the built-in order, so no column is
 * sortable. A school with more roles than one page lists the rest on the next page, each page in this order.
 */
#[Layout('ui::layouts.school')]
class Roles extends Component
{
    use RequiresPermission, SettingsTabs, WithDataTable {
        table as private kitTable;
    }

    /** @var array<string, int>|null this request's active holders per role id */
    private ?array $holders = null;

    /** @return Builder<SchoolRole> */
    protected function query(): Builder
    {
        return SchoolRole::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('name', 'settings.roles.name')
                ->link(fn (SchoolRole $row): string => route('platform.settings.roles.edit', ['school' => $school, 'role' => $row])),
            Column::make('description', 'settings.roles.description')->format(fn (SchoolRole $row): string => $row->description ?? ''),
            Column::make('people', 'settings.roles.people')->format(fn (SchoolRole $row): string => (string) ($this->holders()[$row->id] ?? 0)),
            Column::make('built_in', 'settings.roles.built_in')
                ->format(fn (SchoolRole $row): string => $row->isBuiltIn() ? (string) __('settings.roles.built_in') : '')
                ->badge(fn (SchoolRole $row): ?string => $row->isBuiltIn() ? 'info' : null),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('delete', 'settings.roles.delete')->permission(PermissionRegistry::ROLES_MANAGE)
                ->confirm('settings.roles.delete_confirm')->tone('danger')
                ->visible(fn (SchoolRole $row): bool => ! $row->isBuiltIn())
                ->handle(fn (SchoolRole $row) => app(DeleteSchoolRole::class)->handle($row))
                ->done('settings.roles.deleted'),
        ];
    }

    protected static function perPage(): int
    {
        return 100;
    }

    /** The kit's page, its rows in SchoolRoles::all() order: built-in in Role::staff() order, then custom by name. */
    protected function table(): TableView
    {
        $table = $this->kitTable();
        $position = array_flip(app(SchoolRoles::class)->all()->map(fn (SchoolRole $role): string => $role->id)->all());
        $rank = fn (Model $row): int => $row instanceof SchoolRole ? $position[$row->id] ?? PHP_INT_MAX : PHP_INT_MAX;

        $rows = $table->rows;
        usort($rows, fn (Model $a, Model $b): int => $rank($a) <=> $rank($b));

        return $table->withRows($rows);
    }

    /** @return array<string, int> */
    private function holders(): array
    {
        return $this->holders ??= app(RoleHolders::class)->activeCounts();
    }

    public function render(): View
    {
        return view('settings::livewire.roles', [
            'table' => $this->table(),
            'tabs' => $this->settingsTabs(),
            'addUrl' => $this->addUrlFor(PermissionRegistry::ROLES_MANAGE, 'platform.settings.roles.create'),
        ])->title(__('settings.roles.title'));
    }
}
