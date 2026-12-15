<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A rejected release of a security deposit is frozen too (pilot plan B2.4b review, F4): the freeze of 000034 held
     * only approved and paid rows, so a rejected row's `reason`, `requested_on` or `fee_payment_id` could still be
     * edited at the database. The freeze is declared again with `rejected` among its frozen states; a rejected row
     * cannot leave it either, since `status_as_decided` ties its status to the decision, which approvable freezes.
     */
    public function up(): void
    {
        Schema::table('fee_deposit_releases', function (Blueprint $table) {
            $table->freezeRows(
                settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason', 'paid_on', 'paid_at', 'method', 'paid_from_account_id', 'reference', 'refund_no'],
                changeable: ['status'],
                when: "old.status in ('approved', 'paid', 'rejected')",
                exitTo: ['status' => ['paid', 'void']],
            );
        });
    }

    public function down(): void
    {
        Schema::table('fee_deposit_releases', function (Blueprint $table) {
            $table->freezeRows(
                settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason', 'paid_on', 'paid_at', 'method', 'paid_from_account_id', 'reference', 'refund_no'],
                changeable: ['status'],
                when: "old.status in ('approved', 'paid')",
                exitTo: ['status' => ['paid', 'void']],
            );
        });
    }
};
