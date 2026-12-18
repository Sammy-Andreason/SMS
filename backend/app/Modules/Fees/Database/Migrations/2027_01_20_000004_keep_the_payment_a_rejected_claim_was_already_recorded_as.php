<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A claim rejected because its journal number already stands on a payment for its child (Phase F re-review m2,
     * P123) keeps that payment, so the parent app can show it as already recorded, with the receipt, rather than as
     * "not matched". Set only with the rejection (the row's freeze trigger keeps it from changing after), and only on a
     * rejected claim. It is not the payment the claim was confirmed as (`fee_payment_id`), and many rejected claims
     * may name the same payment.
     */
    public function up(): void
    {
        Schema::table('fee_payment_claims', function (Blueprint $table) {
            $table->tenantForeign('recorded_payment_id', 'fee_payments', nullable: true);
            $table->checkConstraint('recorded_when_rejected', "recorded_payment_id is null or status = 'rejected'");
        });
    }

    public function down(): void
    {
        Schema::table('fee_payment_claims', function (Blueprint $table) {
            $table->dropCheckConstraint('recorded_when_rejected');
            $table->dropForeign(['school_id', 'recorded_payment_id']);
            $table->dropIndex(['school_id', 'recorded_payment_id']);
            $table->dropColumn('recorded_payment_id');
        });
    }
};
