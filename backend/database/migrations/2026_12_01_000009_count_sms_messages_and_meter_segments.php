<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The SMS cap counts messages again (D31's "3 per active student"; the controller's ruling on the Phase A review,
     * revising A6 I3): sms_usage_monthly.count is the messages metered, and the new segments column the segments
     * they took, the unit a gateway bills, metered for cost only. owner_usage_counts.sms_sent sums count, so it reads
     * messages with no change to the definer function.
     *
     * No backfill: no school has sent an SMS where this runs (dev and test were empty; not yet deployed), and the
     * nightly rebuild (RebuildSmsUsageJob) works both columns out again from the deliveries in any case. The table
     * is under forced row-level security, so a migration could not reach a school's rows anyway.
     */
    public function up(): void
    {
        Schema::table('sms_usage_monthly', function (Blueprint $table) {
            $table->integer('segments')->default(0);
            $table->checkConstraint('segments_check', 'segments >= 0');
        });
    }

    public function down(): void
    {
        Schema::table('sms_usage_monthly', function (Blueprint $table) {
            $table->dropCheckConstraint('segments_check');
            $table->dropColumn('segments');
        });
    }
};
