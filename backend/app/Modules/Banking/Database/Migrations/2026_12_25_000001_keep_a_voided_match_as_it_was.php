<?php

declare(strict_types=1);

use App\Modules\Banking\Queries\Schema\MatchTriggers;
use App\Platform\Database\Triggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * A voided match keeps its status (plan F3a, fix round 1): `bank_matches_void_final` refuses a status change on a
     * voided row, so a proposal the accountant turned down is never confirmed afterwards by any writer. No row changes.
     */
    public function up(): void
    {
        MatchTriggers::voidFinal();
    }

    public function down(): void
    {
        Triggers::drop('bank_matches', MatchTriggers::VOID_FINAL);
    }
};
