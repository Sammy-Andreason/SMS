<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The warnings a month was closed over, each with the reason given (design 3.15; plan G4): on the close's own
     * ledger_period_events row, as a JSON object of check name to reason; null when no warning failed, and always
     * null on a reopen.
     */
    public function up(): void
    {
        Schema::table('ledger_period_events', function (Blueprint $table) {
            $table->jsonb('overrides')->nullable();
            $table->checkConstraint('overrides_on_close', "overrides is null or (action = 'closed' and jsonb_typeof(overrides) = 'object')");
        });
    }

    public function down(): void
    {
        Schema::table('ledger_period_events', function (Blueprint $table) {
            $table->dropCheckConstraint('overrides_on_close');
            $table->dropColumn('overrides');
        });
    }
};
