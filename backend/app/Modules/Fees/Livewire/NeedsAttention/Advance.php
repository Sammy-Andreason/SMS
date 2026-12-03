<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\NeedsAttention;

use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\FeesPermission;
use App\Modules\People\Models\Student;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/attention/advance` (design 7.1, D16; C11): Needs attention, the students holding advance while they still owe a
 * charge issued by today (Queries\NeedsAttention::advance()), with what each holds. Apply advance (ApplyAdvance, one
 * student), and Apply all: one student after another in id order, each in its own transaction (C11 carry 1); a
 * refusal (today's month closed) stops it, says how many were done and shows above the table (review M1).
 */
#[Layout('ui::layouts.school')]
class Advance extends Component
{
    use RequiresPermission, WithDataTable, WorklistTab;

    public function applyAllAdvance(): void
    {
        $this->requirePermission(FeesPermission::CHARGE_ADJUST);
        $made = 0;
        try {
            foreach (array_keys($this->toApply()) as $studentId) {
                $made += app(ApplyAdvance::class)->handle((string) $studentId, app(SchoolClock::class)->today());
            }
        } catch (FieldError $e) {
            $this->addError('rowAction', $e->message());
        } finally {
            $this->done('fees.attention.advance_applied', ['count' => $made]);
        }
    }

    /** @return Builder<Student> */
    protected function query(): Builder
    {
        return Student::query()->whereIn('id', array_keys($this->toApply()));
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            self::studentColumn(fn (Student $row): string => $row->fullName(), fn (Student $row): string => $row->id),
            Column::make('advance', 'fees.attention.advance')->format(fn (Student $row): string => ($this->toApply()[$row->id] ?? null)?->format() ?? ''),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('apply', 'fees.attention.apply')->permission(FeesPermission::CHARGE_ADJUST)
                ->handle(fn (Student $row) => $this->done('fees.attention.advance_applied', ['count' => app(ApplyAdvance::class)->handle($row->id, app(SchoolClock::class)->today())])),
        ];
    }

    public function render(): View
    {
        return $this->worklist('advance');
    }
}
