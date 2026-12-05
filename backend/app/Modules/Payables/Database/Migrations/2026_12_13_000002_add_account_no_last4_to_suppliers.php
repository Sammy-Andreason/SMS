<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The last four characters of a supplier's bank account number, in clear, for display ("ending 6789"), so the
     * encrypted number itself never has to be shown (accounting plan, Global Constraints). Set by SaveSupplier with
     * the number; null when there is none.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->text('account_no_last4')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('account_no_last4');
        });
    }
};
