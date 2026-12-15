<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffBankAccountFactory;
use App\Modules\People\StaffBank;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff member's salary account from a date (P3, rulings T8, T9), dated as a position is. The number is cast
 * `encrypted` (never in clear in the database; hidden from serialisation; Auditable redacts every encrypted cast);
 * only account_last4 is ever shown, and only to people.staff.private holders. Written only by ChangeStaffBankAccount.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property StaffBank $bank
 * @property string $account_no_encrypted the account number, decrypted by the cast: 6 to 20 digits
 * @property string $account_last4
 * @property CarbonImmutable $effective_from
 * @property-read Staff $staff
 */
#[Fillable(['staff_id', 'bank', 'account_no_encrypted', 'account_last4', 'effective_from'])]
#[Hidden(['account_no_encrypted'])]
#[Classified(DataClass::Master)]
#[UseFactory(StaffBankAccountFactory::class)]
class StaffBankAccount extends Model
{
    /** @use HasFactory<StaffBankAccountFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'staff_bank_accounts';

    /**
     * @return BelongsTo<Staff, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bank' => StaffBank::class,
            'account_no_encrypted' => 'encrypted',
            'effective_from' => 'immutable_date',
        ];
    }
}
