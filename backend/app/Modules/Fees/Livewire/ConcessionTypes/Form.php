<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\ConcessionTypes;

use App\Modules\Fees\Actions\SaveConcessionType;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** `/fees/concession-types/create` and `/fees/concession-types/{type}/edit`: a concession type's name. */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    public const string PERMISSION = 'fees.setup.manage';

    #[Locked]
    public ?string $recordId = null;

    public string $name = '';

    public function mount(?FeeConcessionType $type = null): void
    {
        $this->requirePermission(self::PERMISSION);

        if ($type?->exists) {
            $this->recordId = $type->id;
            $this->name = $type->name;
        }
    }

    public function save(): void
    {
        $this->requirePermission(self::PERMISSION);
        $type = $this->recordId === null ? null : FeeConcessionType::query()->whereKey($this->recordId)->firstOrFail();

        $saved = $this->handleFieldErrors(fn (): FeeConcessionType => app(SaveConcessionType::class)->handle(['name' => $this->name], $type));

        if ($saved !== null) {
            $this->finishSave(__('fees.types.saved', ['name' => $saved->name]), 'fees.concession-types');
        }
    }

    public function render(): View
    {
        $title = $this->recordId === null ? __('fees.types.add') : __('fees.types.edit', ['name' => $this->name]);

        return view('fees::livewire.concession-type-form', [
            'title' => $title,
            'backUrl' => route('fees.concession-types', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }
}
