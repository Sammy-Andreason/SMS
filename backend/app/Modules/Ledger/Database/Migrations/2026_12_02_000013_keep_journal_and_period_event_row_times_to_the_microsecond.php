<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Journal and LedgerPeriodEvent write every timestamp with microseconds (their dateFormat, for posted_at and at),
     * so created_at and updated_at keep them too, rather than rounding them to the second (B5 re-review). Widening
     * only: no value changes.
     */
    public function up(): void
    {
        foreach (['journals', 'ledger_period_events'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->timestampTz('created_at', 6)->nullable()->change();
                $table->timestampTz('updated_at', 6)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        foreach (['journals', 'ledger_period_events'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->timestampTz('created_at')->nullable()->change();
                $table->timestampTz('updated_at')->nullable()->change();
            });
        }
    }
};
