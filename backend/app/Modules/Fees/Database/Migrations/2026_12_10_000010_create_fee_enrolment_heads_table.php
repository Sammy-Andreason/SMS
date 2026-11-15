<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A head billed to one student only (design 3.5, D9; Config): Hostel or Mess, or any head that applies to
     * selected students, from a month and, once ended, to a month (both firsts of months, to_month the last month
     * billed, included; null while open). The months of one fee enrolment and head never overlap. AssignFeeHead
     * refuses a head that applies to all.
     */
    public function up(): void
    {
        Schema::create('fee_enrolment_heads', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_enrolment_id', 'fee_enrolments');
            $table->tenantForeign('fee_head_id', 'fee_heads');
            $table->date('from_month');
            $table->date('to_month')->nullable();

            $table->noOverlappingDates('from_month', 'to_month', ['fee_enrolment_id', 'fee_head_id']);
            $table->checkConstraint('from_first_of_month', 'extract(day from from_month) = 1');
            $table->checkConstraint('to_first_of_month', 'to_month is null or extract(day from to_month) = 1');
            $table->checkConstraint('months_in_order', 'to_month is null or from_month <= to_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_enrolment_heads');
    }
};
