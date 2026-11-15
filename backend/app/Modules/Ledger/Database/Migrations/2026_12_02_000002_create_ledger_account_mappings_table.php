<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Which account a mapping key (`fees.receivable`) posts to, one per key per school. */
    public function up(): void
    {
        Schema::create('ledger_account_mappings', function (Blueprint $table) {
            $table->tenant();
            $table->text('mapping_key');
            $table->tenantForeign('account_id', 'ledger_accounts');
            $table->unique(['school_id', 'mapping_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_account_mappings');
    }
};
