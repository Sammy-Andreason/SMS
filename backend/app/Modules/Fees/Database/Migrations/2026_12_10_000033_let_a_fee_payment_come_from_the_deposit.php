<?php

declare(strict_types=1);

use App\Modules\Fees\PaymentMethod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pilot plan B2.4a (N5): a fee payment may come from the security deposit, the fees part of a release (method
     * `deposit`). The method CHECK is rebuilt from the enum as it is now, and such a payment, like an opening credit,
     * is paid into no money account. `reference_by_method` names the methods that carry a reference and needs no
     * change: a payment from the deposit carries none. 000016 has run and is not edited.
     */
    public function up(): void
    {
        Schema::table('fee_payments', function (Blueprint $table) {
            $table->replaceEnumCheck('method', PaymentMethod::class);
            $table->dropCheckConstraint('deposit_account_unless_opening');
            $table->checkConstraint('deposit_account_unless_opening', "(method in ('opening', 'deposit')) = (deposit_account_id is null)");
        });
    }

    /** Only while no payment is from the deposit. The method CHECK keeps 'deposit', which the enum still has. */
    public function down(): void
    {
        Schema::table('fee_payments', function (Blueprint $table) {
            $table->dropCheckConstraint('deposit_account_unless_opening');
            $table->checkConstraint('deposit_account_unless_opening', "(method = 'opening') = (deposit_account_id is null)");
        });
    }
};
