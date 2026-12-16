<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A paid release of a security deposit may be voided (pilot plan B2.5; plan ruling R37: as a fee payment is, D20).
     * The freeze of 000034 (with `rejected` frozen by 000035) made `paid` and `void` both exits, so a paid release could never leave `paid`. The freeze is
     * declared again with `void` among its frozen states (with approved, paid and rejected) and no exits: from approval on nothing changes but the status
     * and the paid and void columns (each set once), and the status stays approved, paid, rejected or void. Its moves are
     * approved to paid, approved to void and paid to void; the way back is shut by the CHECKs, not by the trigger:
     * `paid_as_marked` (a row with `paid_on` set is paid or void, and `paid_on` is set once), and `void_complete` (a
     * void row has `voided_at`, which is set once).
     */
    public function up(): void
    {
        Schema::table('fee_deposit_releases', function (Blueprint $table) {
            $table->freezeRows(
                settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason', 'paid_on', 'paid_at', 'method', 'paid_from_account_id', 'reference', 'refund_no'],
                changeable: ['status'],
                when: "old.status in ('approved', 'paid', 'rejected', 'void')",
            );
        });
    }

    public function down(): void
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
};
