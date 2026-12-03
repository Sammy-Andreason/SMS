<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The ended-link freeze made again as freezeOnceSet now makes it: AFTER UPDATE, as freezeRows runs, so it sees the
     * row as written after every BEFORE trigger (Task 22 re-review R2). Same name, same rule.
     */
    public function up(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->dropFreezeOnceSet('ended_at');
            $table->freezeOnceSet('ended_at');
        });
    }

    public function down(): void
    {
        // Rolling back only this migration keeps the AFTER timing on purpose: the rule is the same either way, and
        // AFTER is the safer of the two. The earlier migration's own down() drops the trigger.
    }
};
