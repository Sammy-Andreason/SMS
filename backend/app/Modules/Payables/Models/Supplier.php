<?php

declare(strict_types=1);

namespace App\Modules\Payables\Models;

use App\Modules\Payables\Database\Factories\SupplierFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A supplier the school buys from (design 3.9), the party on accounts payable's lines. Archived, never deleted.
 * Written by SaveSupplier, ArchiveSupplier and RestoreSupplier. The bank account number is encrypted at rest,
 * redacted in the audit log and never shown: screens show its last four characters (`account_no_last4`).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $tax_no
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $bank_name
 * @property string|null $bank_account_no
 * @property string|null $account_no_last4 the number's last four characters, in clear, for display
 * @property string|null $default_expense_account_id
 * @property int $payment_terms_days
 * @property Carbon|null $archived_at
 */
#[Fillable(['name', 'tax_no', 'phone', 'email', 'bank_name', 'bank_account_no', 'account_no_last4', 'default_expense_account_id', 'payment_terms_days', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(SupplierFactory::class)]
class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'suppliers';

    /**
     * Suppliers not archived: those offered.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function live(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * Auditable passes every other value through the casts, which would decrypt the account number into the log.
     *
     * @return list<string>
     */
    protected function auditRedact(): array
    {
        return ['bank_account_no'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['bank_account_no' => 'encrypted', 'payment_terms_days' => 'integer', 'archived_at' => 'datetime'];
    }
}
