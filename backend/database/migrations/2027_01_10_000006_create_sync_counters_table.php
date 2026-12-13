<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The change counters of offline sync (ARCHITECTURE 6.3; Draft): one row per school and stream (`attendance`),
     * whose value is the last change number handed out. Platform\Sync\SyncCounter locks the row and steps it inside
     * the transaction that writes the change, so the numbers become visible in commit order and a pull's cursor never
     * skips a row (a Postgres sequence would).
     */
    public function up(): void
    {
        Schema::create('sync_counters', function (Blueprint $table) {
            $table->tenant();
            $table->text('stream');
            $table->bigInteger('value')->default(0);
            $table->unique(['school_id', 'stream']);
            $table->checkConstraint('value_check', 'value >= 0');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_counters');
    }
};
