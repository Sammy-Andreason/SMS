<?php

declare(strict_types=1);

namespace App\Platform\Owner\Livewire;

use App\Platform\Http\FieldError;
use App\Platform\Identity\SmsSwitch;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Owner\Actions\SetSchoolActive;
use App\Platform\Owner\Actions\SetSmsCap;
use App\Platform\Owner\Actions\SetWebsiteDomain;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Owner\OwnerUsage;
use App\Platform\Owner\SupportGrantsActive;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/owner`: every school with its name, address and whether it is active, its usage counts (OwnerUsage: counts
 * only, never a record), Deactivate / Activate behind a confirm, and "Open school" while the school has granted
 * support access (SupportGrantsActive). No school is current here; the owner reaches a school's data only through
 * that link, under a grant, as support. The SMS columns show this month's SMS and the cap in force; "SMS cap" opens
 * an editor for the school's cap above the table (SetSmsCap); all three only while SMS is on (SmsSwitch). "Website domain" opens the same kind of editor for the
 * school's own domain, which serves its public website (SetWebsiteDomain).
 */
#[Layout('owner::layouts.owner')]
class Schools extends Component
{
    use HandlesFieldErrors, RequiresPlatformOwner, WithDataTable;

    /** The school whose SMS cap is being edited (the "SMS cap" row action opens the editor); null when none is. */
    #[Locked]
    public ?string $capSchoolId = null;

    /** The cap as typed: a whole number, or empty for the default rate. */
    public string $cap = '';

    /** The school whose website domain is being edited (the "Website domain" row action); null when none is. */
    #[Locked]
    public ?string $domainSchoolId = null;

    /** The domain as typed; empty removes it. */
    public string $domain = '';

    /** @var array<string, array{students: int, staff: int, active_users: int, sms_sent: int}>|null this request's counts */
    private ?array $usage = null;

    /** @var array<string, Carbon>|null this request's active grants, by school id */
    private ?array $grants = null;

    /** @return Builder<School> */
    protected function query(): Builder
    {
        return School::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('name', 'owner.schools.name')->sortable()->searchable(),
            Column::make('slug', 'owner.schools.slug')->sortable()->searchable(),
            Column::make('is_active', 'owner.schools.status')
                ->format(fn (School $row): string => __($row->is_active ? 'owner.schools.active' : 'owner.schools.inactive'))
                ->badge(fn (School $row): string => $row->is_active ? 'good' : 'mute'),
            Column::make('students', 'owner.schools.students')->format(fn (School $row): string => (string) $this->usageOf($row)['students']),
            Column::make('staff', 'owner.schools.staff')->format(fn (School $row): string => (string) $this->usageOf($row)['staff']),
            Column::make('active_users', 'owner.schools.active_users')->format(fn (School $row): string => (string) $this->usageOf($row)['active_users']),
            ...(SmsSwitch::on() ? [
                Column::make('sms_sent', 'owner.schools.sms_sent')->format(fn (School $row): string => (string) $this->usageOf($row)['sms_sent']),
                Column::make('sms_monthly_cap', 'owner.schools.sms_cap')->format(fn (School $row): string => $this->capOf($row)),
            ] : []),
            Column::make('website_domain', 'owner.schools.website_domain')->format(fn (School $row): string => $row->website_domain ?? ''),
            Column::make('support', 'owner.schools.support')
                ->format(fn (School $row): string => isset($this->grants()[$row->id]) ? (string) __('owner.schools.open') : '')
                ->link(fn (School $row): ?string => isset($this->grants()[$row->id]) ? route('school.home', ['school' => $row]) : null),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'status',
                'owner.schools.status',
                fn (): array => ['active' => 'owner.schools.active', 'inactive' => 'owner.schools.inactive'],
                fn (Builder $query, string $value) => $query->where('is_active', $value === 'active'),
            ),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('deactivate', 'owner.schools.deactivate')
                ->permission(EnsurePlatformOwner::ABILITY)
                ->confirm('owner.schools.deactivate_confirm')
                ->tone('danger')
                ->visible(fn (School $row): bool => $row->is_active)
                ->handle(fn (School $row) => app(SetSchoolActive::class)->handle($row, false)),
            RowAction::make('activate', 'owner.schools.activate')
                ->permission(EnsurePlatformOwner::ABILITY)
                ->confirm('owner.schools.activate_confirm')
                ->visible(fn (School $row): bool => ! $row->is_active)
                ->handle(fn (School $row) => app(SetSchoolActive::class)->handle($row, true)),
            RowAction::make('sms_cap', 'owner.schools.set_sms_cap')
                ->permission(EnsurePlatformOwner::ABILITY)
                ->visible(fn (School $row): bool => SmsSwitch::on())
                ->handle(fn (School $row) => $this->editSmsCap($row)),
            RowAction::make('website_domain', 'owner.schools.set_website_domain')
                ->permission(EnsurePlatformOwner::ABILITY)
                ->handle(fn (School $row) => $this->editWebsiteDomain($row)),
        ];
    }

    /** @return array{students: int, staff: int, active_users: int, sms_sent: int} */
    private function usageOf(School $school): array
    {
        $this->usage ??= app(OwnerUsage::class)->all();

        return $this->usage[$school->id] ?? ['students' => 0, 'staff' => 0, 'active_users' => 0, 'sms_sent' => 0];
    }

    /**
     * The SMS cap in force (ruling R3): the owner's number, or the default rate x the active students the usage
     * counts already hold (the very count SmsUsage::cap() multiplies), marked as the default.
     */
    private function capOf(School $school): string
    {
        return $school->sms_monthly_cap !== null
            ? (string) $school->sms_monthly_cap
            : (string) __('owner.schools.sms_cap_default', ['cap' => SmsUsage::defaultCap($this->usageOf($school)['students'])]);
    }

    /** Opens the cap editor for $school, holding the number the owner set (empty: the default rate). */
    private function editSmsCap(School $school): void
    {
        $this->resetErrorBag();
        $this->capSchoolId = $school->id;
        $this->cap = $school->sms_monthly_cap === null ? '' : (string) $school->sms_monthly_cap;
    }

    /** Saves the cap through SetSmsCap: a whole number fixes it, empty returns the school to the default rate. */
    public function saveSmsCap(): void
    {
        if ($this->capSchoolId === null) {
            return;
        }

        $school = School::query()->findOrFail($this->capSchoolId);
        $typed = trim($this->cap);

        // The screen only reads the number; SetSmsCap decides which numbers a cap may be.
        $saved = $this->attempt(fn () => app(SetSmsCap::class)->handle($school, match (true) {
            $typed === '' => null,
            ctype_digit($typed) => (int) $typed,
            default => throw new FieldError('cap', 'owner.sms_cap.invalid'),
        }));

        if ($saved) {
            $this->cancelSmsCap();
            session()->flash('status', __('owner.sms_cap.saved', ['name' => $school->name]));
        }
    }

    public function cancelSmsCap(): void
    {
        $this->capSchoolId = null;
        $this->cap = '';
        $this->resetErrorBag('cap');
    }

    /** Opens the domain editor for $school, holding its domain (empty: none). */
    private function editWebsiteDomain(School $school): void
    {
        $this->resetErrorBag();
        $this->domainSchoolId = $school->id;
        $this->domain = $school->website_domain ?? '';
    }

    /** Saves the domain through SetWebsiteDomain, which tidies what was typed and decides what a domain may be. */
    public function saveWebsiteDomain(): void
    {
        if ($this->domainSchoolId === null) {
            return;
        }

        $school = School::query()->findOrFail($this->domainSchoolId);

        if ($this->attempt(fn () => app(SetWebsiteDomain::class)->handle($school, $this->domain))) {
            $this->cancelWebsiteDomain();
            session()->flash('status', __('owner.website_domain.saved', ['name' => $school->name]));
        }
    }

    public function cancelWebsiteDomain(): void
    {
        $this->domainSchoolId = null;
        $this->domain = '';
        $this->resetErrorBag('domain');
    }

    /** @return array<string, Carbon> */
    private function grants(): array
    {
        return $this->grants ??= app(SupportGrantsActive::class)->all();
    }

    public function render(): View
    {
        $editing = $this->capSchoolId === null ? null : School::query()->find($this->capSchoolId);

        return view('owner::livewire.schools', [
            'domainSchool' => $this->domainSchoolId === null ? null : School::query()->find($this->domainSchoolId),
            'capSchool' => $editing,
            'capRate' => SmsUsage::rate(),
            'capStudents' => $students = $editing === null ? 0 : $this->usageOf($editing)['students'],
            'capDefault' => SmsUsage::defaultCap($students),
            'eyebrow' => 'owner.eyebrow',
            'title' => 'owner.schools.title',
            'subtitle' => 'owner.schools.subtitle',
            'table' => $this->table(),
            'addUrl' => route('owner.schools.create'),
            'addLabel' => 'owner.schools.add',
        ])->title(__('owner.schools.title'));
    }
}
