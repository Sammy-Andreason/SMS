<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * An ad hoc head for every student, with a code no template head has (`X` and five random letters), on two new
 * income accounts of the current school (the ledger's own factory makes them).
 *
 * @extends Factory<FeeHead>
 */
class FeeHeadFactory extends Factory
{
    protected $model = FeeHead::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $code = 'X'.Str::upper(Str::random(5));

        return [
            'code' => $code,
            'name' => "Head {$code}",
            'system_key' => null,
            'basis' => FeeBasis::AdHoc,
            'applies_to' => FeeAppliesTo::All,
            'income_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Income])->id,
            'concession_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Income])->id,
            'position' => 1,
            'archived_at' => null,
        ];
    }
}
