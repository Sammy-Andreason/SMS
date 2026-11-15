<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\Schema\ScheduleTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A price of a schedule version (design 3.3; Config): a head, for one class or (class_id null) every class, a
     * row for a class overriding the every-class one. For a plan head the amount is one month's price; for a once
     * head the whole amount. One line per head and class (nulls not distinct). Unchanged once the version is
     * published (fee_schedule_lines_published).
     */
    public function up(): void
    {
        Schema::create('fee_schedule_lines', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_schedule_version_id', 'fee_schedule_versions');
            $table->tenantForeign('fee_head_id', 'fee_heads');
            $table->tenantForeign('class_id', 'classes', nullable: true);
            $table->money('amount', positive: true);

            $table->unique(['school_id', 'fee_schedule_version_id', 'fee_head_id', 'class_id'])->nullsNotDistinct();
        });

        ScheduleTriggers::createDraftOnlyCheck('fee_schedule_lines');
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_schedule_lines');
    }
};
