<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gapless document numbers (receipts, journals, vouchers; D28), one row per counter and scope (a financial year,
     * say) a school has used. next_value is the number the next Numbering::next() hands out. Config with no model:
     * Platform\Numbering writes it, and every number it gives is audited on its document instead.
     */
    public function up(): void
    {
        Schema::create('document_counters', function (Blueprint $table) {
            $table->tenant();
            $table->text('counter_key');
            $table->text('scope');
            $table->bigInteger('next_value')->default(1);
            $table->unique(['school_id', 'counter_key', 'scope']);
            $table->checkConstraint('next_value_check', 'next_value >= 1');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_counters');
    }
};
