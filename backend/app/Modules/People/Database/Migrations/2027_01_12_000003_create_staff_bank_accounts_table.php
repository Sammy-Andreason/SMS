<?php

declare(strict_types=1);

use App\Modules\People\StaffBank;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Master. A staff member's salary account from a date (Stage 2 part 2, P3, rulings T8, T9): the bank, the number
     * encrypted (never in clear, as a CID) with its last four digits beside it for display. Dated as a position is.
     * Written only by ChangeStaffBankAccount.
     */
    public function up(): void
    {
        Schema::create('staff_bank_accounts', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->enum_check('bank', StaffBank::class);
            $table->text('account_no_encrypted');
            $table->text('account_last4');
            $table->date('effective_from');

            $table->unique(['school_id', 'staff_id', 'effective_from']);
            $table->checkConstraint('account_last4_digits', "account_last4 ~ '^[0-9]{4}$'");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_bank_accounts');
    }
};
