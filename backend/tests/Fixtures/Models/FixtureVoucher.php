<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalRule;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Factories\FixtureVoucherFactory;
use Tests\Support\Fixtures;

/**
 * An approvable fixture document (fixture_vouchers): approved by `voucher.approve` above the money setting
 * `voucher.approval_limit` (Fixtures::enableApprovals), never by its maker. Stands in the approvals dataset until
 * C6 adds the real approvable models.
 *
 * @property string $id
 * @property string $description
 * @property Money $amount
 * @property string|null $submitted_by_user_id
 */
#[Fillable(['description', 'amount', 'submitted_by_user_id'])]
#[Classified(DataClass::Master)]
#[UseFactory(FixtureVoucherFactory::class)]
class FixtureVoucher extends Model implements Approvable
{
    /** @use HasFactory<FixtureVoucherFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fixture_vouchers';

    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule(Fixtures::VOUCHER_APPROVE, Fixtures::VOUCHER_LIMIT);
    }

    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    public function approvalAmount(): Money
    {
        return $this->amount;
    }

    protected function casts(): array
    {
        return ['amount' => MoneyCast::class];
    }
}
