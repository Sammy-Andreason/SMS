<?php

declare(strict_types=1);

use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** An account keeps its system key from the day it has one, lines or not (Phase B fix wave re-review). */
    public function up(): void
    {
        JournalTriggers::createSystemKeyGuard();
    }

    public function down(): void
    {
        JournalTriggers::dropSystemKeyGuard();
    }
};
