<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\FeeHeads;

use App\Modules\Fees\Actions\SaveFeeHead;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Support\HeadAccounts;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/fees/heads/create` and `/fees/heads/{head}/edit`: a head's code, name, basis, who it applies to, and its income
 * and concession accounts, picked from the chart's live postable income accounts (SaveFeeHead re-checks them). A new
 * head's concession account is the template's (`fees.concessions`) when the chart has it. A system head's basis and
 * who it applies to are shown, not changed.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    public const string PERMISSION = 'fees.setup.manage';

    /** Action fields shown under another name here (an account picked is no locked id, so not named `...Id`). */
    private const array FIELDS = ['income_account_id' => 'incomeAccount', 'concession_account_id' => 'concessionAccount'];

    #[Locked]
    public ?string $recordId = null;

    #[Locked]
    public bool $system = false;

    public string $code = '';

    public string $name = '';

    public string $basis = '';

    public string $appliesTo = 'all';

    public string $incomeAccount = '';

    public string $concessionAccount = '';

    public function mount(?FeeHead $head = null): void
    {
        $this->requirePermission(self::PERMISSION);

        if ($head?->exists) {
            $this->recordId = $head->id;
            $this->system = $head->system_key !== null;
            $this->code = $head->code;
            $this->name = $head->name;
            $this->basis = $head->basis->value;
            $this->appliesTo = $head->applies_to->value;
            $this->incomeAccount = $head->income_account_id;
            $this->concessionAccount = $head->concession_account_id;

            return;
        }

        $this->concessionAccount = app(HeadAccounts::class)->defaultConcessionAccount() ?? '';
    }

    public function save(): void
    {
        $this->requirePermission(self::PERMISSION);
        $head = $this->recordId === null ? null : FeeHead::query()->whereKey($this->recordId)->firstOrFail();

        $saved = $this->handleFieldErrors(fn (): FeeHead => app(SaveFeeHead::class)->handle([
            'code' => $this->code, 'name' => $this->name, 'basis' => $this->basis, 'applies_to' => $this->appliesTo,
            'income_account_id' => $this->incomeAccount, 'concession_account_id' => $this->concessionAccount,
        ], $head), fields: self::FIELDS);

        if ($saved !== null) {
            $this->finishSave(__('fees.heads.saved', ['name' => $saved->name]), 'fees.heads');
        }
    }

    public function render(): View
    {
        $title = $this->recordId === null ? __('fees.heads.add') : __('fees.heads.edit', ['name' => $this->name]);

        return view('fees::livewire.head-form', [
            'title' => $title,
            'backUrl' => route('fees.heads', ['school' => app(CurrentSchool::class)->require()]),
            'basisOptions' => self::labels(FeeBasis::cases(), 'fees.basis.'),
            'appliesToOptions' => self::labels(FeeAppliesTo::cases(), 'fees.applies_to.'),
            'incomeAccounts' => app(HeadAccounts::class)->options(),
        ])->title($title);
    }

    /**
     * @param  list<FeeBasis>|list<FeeAppliesTo>  $cases
     * @return array<string, string> value => its label
     */
    private static function labels(array $cases, string $prefix): array
    {
        $labels = [];
        foreach ($cases as $case) {
            $labels[$case->value] = __($prefix.$case->value);
        }

        return $labels;
    }
}
