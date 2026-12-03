<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\Schema\SettlementTriggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * C10b fix round 1 (review M5): the refunds' line check raises a refund of a voided payment under its own name,
     * `fee_refunds_of_standing_payment`, not under the trigger's (`fee_refunds_within_line`, which stays "never used
     * beyond its amount"), so RequestRefund answers each backstop with its own refusal. The checks are otherwise as
     * 000020 installed them; this reinstalls them (create or replace). down() is the same body: the name is only
     * what the refusal says, and nothing reads the old one.
     */
    public function up(): void
    {
        SettlementTriggers::createRefundChecks();
    }

    public function down(): void
    {
        SettlementTriggers::createRefundChecks();
    }
};
