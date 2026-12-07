<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Statement lines set aside (Phase F review I-4, ruling; revisits F2's I2).
     *
     * `bank_line_set_asides` (Fact, voidable): a statement line of a bank (its details row) that should not be there, a
     * line doubled by an overlapping import, set aside by whoever reconciles, with the reason, who and when. A line set
     * aside is out of matching, of the unmatched reads and of the figures (Queries\LinesInBooks); the statement's
     * balances are the bank's own, so setting a genuine line aside hides nothing: the difference stays. Undone by its
     * void (the three void columns, set once together); a voided row is kept and counts for nothing. One standing per
     * line. Frozen once written but for the void.
     */
    public function up(): void
    {
        Schema::create('bank_line_set_asides', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bank_statement_line_id', 'bank_statement_lines');
            $table->tenantForeign('bank_account_id', 'bank_accounts');
            $table->text('reason');
            $table->foreignUuid('set_aside_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('set_aside_at');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('set_aside_by_user_id');
            $table->index('voided_by_user_id');

            $table->uniqueWhere('bank_line_set_asides_line_once', ['school_id', 'bank_statement_line_id'], 'voided_at is null');
            $table->checkConstraint('reason_given', "btrim(reason) <> ''");
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_line_set_asides');
    }
};
