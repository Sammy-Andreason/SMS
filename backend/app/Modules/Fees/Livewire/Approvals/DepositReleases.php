<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Approvals;

use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\RejectDepositRelease;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/approvals/deposits` (pilot plan B2.4b): the releases of security deposits waiting for this user's decision,
 * which FeeApprovals lists (with fees.deposit.approve, never their own, D34): the student, what the books hold of their
 * deposit, the three parts, what the student owes now (less the advance they hold, as approval checks it), the reason and who asked; each with Approve and Reject (with a
 * reason), each confirmed, through ApproveDepositRelease and RejectDepositRelease, which ask ApprovalGuard again. A
 * kit table with the kit's own row-action dialogs, as the other tabs are.
 */
#[Layout('ui::layouts.school')]
class DepositReleases extends Component
{
    use RequiresPermission, WithDataTable;

    /** @var list<string>|null the students of the waiting releases, read once a render (waitingStudents()) */
    private ?array $waiting = null;

    /** @var array<string, Money>|null what the books hold per student of the waiting releases, read once a render */
    private ?array $held = null;

    /** @var array<string, Money>|null what each waiting release's student owes now, read once a render */
    private ?array $owed = null;

    /** @var array<string, array{through: CarbonImmutable, amount: Money}>|null what is still to be billed to each leaver among them */
    private ?array $still = null;

    /** @var array<string, string>|null the live offers' lines by student id, read once a render (offers()) */
    private ?array $offers = null;

    /** @return Builder<FeeDepositRelease> */
    protected function query(): Builder
    {
        return FeeApprovals::depositReleases()->with(['student', 'maker']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('student', 'fees.approvals.student')->format(fn (FeeDepositRelease $row): string => $row->student->fullName()),
            Column::make('held', 'fees.approvals.deposit.held')->format(fn (FeeDepositRelease $row): string => $this->heldBy($row->student_id)->format()),
            Column::make('refund_amount', 'fees.approvals.deposit.refund')->format(fn (FeeDepositRelease $row): string => $row->refund_amount->format()),
            Column::make('damages_amount', 'fees.approvals.deposit.damages')->format(fn (FeeDepositRelease $row): string => $row->damages_amount->format()),
            Column::make('fees_amount', 'fees.approvals.deposit.fees')->format(fn (FeeDepositRelease $row): string => $row->fees_amount->format()),
            Column::make('owed', 'fees.approvals.deposit.owed')->format(fn (FeeDepositRelease $row): string => $this->owedBy($row->student_id)->format()
                .(($hint = PlanDiscountOffers::owedNowHint($this->offers(), $row->student_id)) === null ? '' : ' · '.$hint)
                .(($still = LeaverCharges::stillToBillText($this->stillToBill(), $row->student_id)) === null ? '' : ' · '.$still)),
            Column::make('reason', 'fees.approvals.reason'),
            Column::make('maker', 'fees.approvals.asked_by')->format(fn (FeeDepositRelease $row): string => $row->maker->display_name),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('approve_deposit_release', 'fees.approvals.approve')->permission(FeesPermission::DEPOSIT_APPROVE)
                ->confirm('fees.approvals.approve_deposit_confirm')->warning(fn (FeeDepositRelease $row): string => (string) __('fees.approvals.deposit_warning'))
                ->handle(fn (FeeDepositRelease $row) => app(ApproveDepositRelease::class)->handle($row))->done('ui.table.approved'),
            RowAction::make('reject_deposit_release', 'fees.approvals.reject')->permission(FeesPermission::DEPOSIT_APPROVE)
                ->confirm('fees.approvals.reject_deposit_confirm', reason: true)->tone('danger')
                ->handle(fn (FeeDepositRelease $row, ?string $reason) => app(RejectDepositRelease::class)->handle($row, $reason))->done('ui.table.rejected'),
        ];
    }

    public function render(): View
    {
        return view('fees::livewire.approvals', ['tab' => 'deposits', 'table' => $this->table()])->title(__('fees.approvals.title'));
    }

    private function heldBy(string $studentId): Money
    {
        $this->held ??= DepositsHeld::perStudent($this->waitingStudents());

        return $this->held[$studentId] ?? Money::zero();
    }

    /**
     * What $studentId owes now as approval checks it (Outstanding::owedNow(): the charges issued by today less the
     * advance held), for every student of the waiting releases in one read a render.
     */
    private function owedBy(string $studentId): Money
    {
        if ($this->owed === null) {
            $this->owed = Outstanding::owedNow($this->waitingStudents(), self::today());
        }

        return $this->owed[$studentId] ?? Money::zero();
    }

    /**
     * What is still to be billed to each student of the waiting releases who has left (LeaverCharges::stillToBill(),
     * final review A, I3), read once a render.
     *
     * @return array<string, array{through: CarbonImmutable, amount: Money}>
     */
    private function stillToBill(): array
    {
        return $this->still ??= LeaverCharges::stillToBill($this->waitingStudents(), self::today());
    }

    /**
     * The live plan discount offers of the waiting releases' students, one line each (PlanDiscountOffers::byStudent()),
     * read once a render: owed now is then the net price, which the row says (ledger m62).
     *
     * @return array<string, string>
     */
    private function offers(): array
    {
        return $this->offers ??= PlanDiscountOffers::byStudent($this->waitingStudents(), self::today());
    }

    /** The school's today as a calendar day. */
    private static function today(): CarbonImmutable
    {
        return CalendarDay::of(app(SchoolClock::class)->today());
    }

    /** @return list<string> the students of the waiting releases */
    private function waitingStudents(): array
    {
        return $this->waiting ??= array_values(array_unique(FeeApprovals::depositReleases()->get(['student_id'])->map(fn (FeeDepositRelease $row): string => $row->student_id)->all()));
    }
}
