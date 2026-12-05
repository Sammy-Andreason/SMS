<?php

declare(strict_types=1);

use App\Modules\Payables\Queries\Schema\BillTriggers;
use App\Platform\Database\Triggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * A bill moves to void with its decision as it was (plan E2b, review m6; BillTriggers::voidKeepsDecision): a draft
     * or a bill waiting is withdrawn undecided, and only a bill approved before keeps its approval and entry date as a
     * void, so no write can make a bill look approved and voided without its journals.
     */
    public function up(): void
    {
        BillTriggers::voidKeepsDecision();
    }

    public function down(): void
    {
        Triggers::drop('bills', BillTriggers::VOID_KEEPS_DECISION);
    }
};
