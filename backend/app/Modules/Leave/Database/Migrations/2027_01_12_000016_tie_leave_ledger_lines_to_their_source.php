<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ties a leave ledger line to what made it at the database (plan L2 review m4): a line written for an opening is
     * of that opening's staff member and leave type, and a line written for a request is of that request's staff
     * member, leave type and leave year. Composite foreign keys on top of the plain ones, each needing a matching
     * unique key on its parent (the id alone is unique already, so these add no new rule there). An opening's lines
     * sit in its own year or the year before (a carry out or a lapse at the close), so their year stays the writer's
     * to keep (ruling T170).
     */
    public function up(): void
    {
        Schema::table('leave_year_openings', function (Blueprint $table) {
            $table->unique(['school_id', 'id', 'staff_id', 'leave_type_id'], 'leave_year_openings_staff_type_unique');
        });

        Schema::table('leave_requests', function (Blueprint $table) {
            $table->unique(['school_id', 'id', 'staff_id', 'leave_type_id', 'leave_year'], 'leave_requests_staff_type_year_unique');
        });

        Schema::table('leave_ledger', function (Blueprint $table) {
            $table->foreign(['school_id', 'opening_id', 'staff_id', 'leave_type_id'], 'leave_ledger_opening_source_foreign')
                ->references(['school_id', 'id', 'staff_id', 'leave_type_id'])->on('leave_year_openings')->restrictOnDelete();
            $table->index(['school_id', 'opening_id', 'staff_id', 'leave_type_id'], 'leave_ledger_opening_source_index');

            $table->foreign(['school_id', 'leave_request_id', 'staff_id', 'leave_type_id', 'leave_year'], 'leave_ledger_request_source_foreign')
                ->references(['school_id', 'id', 'staff_id', 'leave_type_id', 'leave_year'])->on('leave_requests')->restrictOnDelete();
            $table->index(['school_id', 'leave_request_id', 'staff_id', 'leave_type_id', 'leave_year'], 'leave_ledger_request_source_index');
        });
    }

    public function down(): void
    {
        Schema::table('leave_ledger', function (Blueprint $table) {
            $table->dropForeign('leave_ledger_request_source_foreign');
            $table->dropIndex('leave_ledger_request_source_index');
            $table->dropForeign('leave_ledger_opening_source_foreign');
            $table->dropIndex('leave_ledger_opening_source_index');
        });

        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropUnique('leave_requests_staff_type_year_unique');
        });

        Schema::table('leave_year_openings', function (Blueprint $table) {
            $table->dropUnique('leave_year_openings_staff_type_unique');
        });
    }
};
