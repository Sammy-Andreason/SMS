<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a journal was posted, and when a month was closed or reopened, to the microsecond (B5 review, m7), so
     * ledger:verify can tell a posting from a close in the same second. Widening only: no value changes.
     */
    public function up(): void
    {
        Schema::table('journals', function (Blueprint $table) {
            $table->timestampTz('posted_at', 6)->change();
        });
        Schema::table('ledger_period_events', function (Blueprint $table) {
            $table->timestampTz('at', 6)->change();
        });
    }

    public function down(): void
    {
        Schema::table('journals', function (Blueprint $table) {
            $table->timestampTz('posted_at')->change();
        });
        Schema::table('ledger_period_events', function (Blueprint $table) {
            $table->timestampTz('at')->change();
        });
    }
};
