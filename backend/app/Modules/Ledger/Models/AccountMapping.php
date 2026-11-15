<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\AccountMappingFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The account a mapping key (`fees.receivable`, `ledger.opening_equity`) posts to in this school. A mapped account
 * cannot be archived.
 *
 * @property string $id
 * @property string $school_id
 * @property string $mapping_key
 * @property string $account_id
 * @property-read LedgerAccount $account
 */
#[Fillable(['mapping_key', 'account_id'])]
#[Classified(DataClass::Config)]
#[UseFactory(AccountMappingFactory::class)]
class AccountMapping extends Model
{
    /** @use HasFactory<AccountMappingFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'ledger_account_mappings';

    /**
     * @return BelongsTo<LedgerAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
