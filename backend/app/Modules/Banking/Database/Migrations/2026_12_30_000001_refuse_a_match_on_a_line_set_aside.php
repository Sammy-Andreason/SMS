<?php

declare(strict_types=1);

use App\Modules\Banking\Queries\Schema\MatchTriggers;
use App\Platform\Database\Triggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * A statement line set aside is refused a match by the database too (phase F wave C), as MatchByHand refuses it: the
     * trigger `bank_matches_within_set_aside` beside `bank_matches_within`. No row changes.
     */
    public function up(): void
    {
        MatchTriggers::notSetAside();
    }

    public function down(): void
    {
        Triggers::drop('bank_matches', MatchTriggers::NOT_SET_ASIDE);
    }
};
