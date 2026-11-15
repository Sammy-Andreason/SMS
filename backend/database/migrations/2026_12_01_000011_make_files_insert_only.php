<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * files was insert-only by revoked grants alone, so the table owner could still change a row (Phase A review
     * M7). A stored receipt is evidence and its sha256 proves a reprint is the same bytes (ARCHITECTURE 8.1), so it
     * gets the insert-only trigger now, which refuses every role; a later retention purge goes through the owner's
     * purge setting (BlueprintMacros::PURGE_FACTS).
     */
    public function up(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->dropMatchingParents('insert_only');
        });
    }
};
