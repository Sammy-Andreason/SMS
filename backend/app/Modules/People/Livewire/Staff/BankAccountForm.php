<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Staff;

use App\Modules\People\Actions\ChangeStaffBankAccount;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBankAccount;
use App\Modules\People\StaffBank;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/staff/{staff}/bank`: a staff member's salary account from a date (ChangeStaffBankAccount, P3). people.staff.manage
 * and people.staff.private, both checked on every request. The stored number is never component state: the form
 * starts with the bank in force, a blank number and the school's today. A refusal on a record stronger than the actor
 * (T10) shows on the form itself, above its fields.
 */
#[Layout('ui::layouts.school')]
class BankAccountForm extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The refusal on a record stronger than the actor (WithinOwnRoles, field `roles`) is the form's own (P3-m2). */
    private const array FIELDS = ['roles' => 'formError'];

    #[Locked]
    public string $recordId = '';

    public string $bank = '';

    public string $accountNo = '';

    public string $effectiveFrom = '';

    /** This request's staff row (not state). */
    private ?Staff $loaded = null;

    public function boot(): void
    {
        // Every request, not only the first: the access is resolved per request.
        $this->requirePermission('people.staff.manage');
        $this->requirePermission('people.staff.private');
    }

    public function mount(Staff $staff): void
    {
        $this->recordId = $staff->id;
        $this->loaded = $staff;
        $this->bank = $staff->currentBankAccount()->bank->value ?? '';
        $this->effectiveFrom = app(SchoolClock::class)->today()->toDateString();
    }

    public function save(): void
    {
        $staff = $this->record();

        $saved = $this->handleFieldErrors(fn (): StaffBankAccount => app(ChangeStaffBankAccount::class)->handle($staff, [
            'bank' => $this->bank,
            'account_no' => $this->accountNo,
            'effective_from' => $this->effectiveFrom,
        ]), fields: self::FIELDS);

        if ($saved !== null) {
            $this->accountNo = '';
            $this->finishSave(__('people.staff.bank.saved', ['name' => $staff->name]), 'people.staff.show', ['staff' => $staff]);
        }
    }

    private function record(): Staff
    {
        return $this->loaded ??= Staff::query()->whereKey($this->recordId)->firstOrFail();
    }

    public function render(): View
    {
        $staff = $this->record();
        $title = __('people.staff.bank.change_for', ['name' => $staff->name]);

        return view('people::livewire.staff-bank-form', [
            'heading' => $title,
            'banks' => StaffBank::options(),
            'backUrl' => route('people.staff.show', ['school' => app(CurrentSchool::class)->require(), 'staff' => $staff]),
        ])->title($title);
    }
}
