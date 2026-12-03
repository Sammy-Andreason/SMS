<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How much of a payment is for each student (design 3.6; Fact, insert-only): one transfer can pay for siblings
     * (D17), one line per student. Never changed or removed. A payment's lines add up to it, and it has at least one
     * (linesSumTo: a deferred check, forced immediate by RecordPayment once it has written them,
     * ConstraintMode::check('fee_payment_lines_sum')). What of a line its allocations in force do not take is the
     * student's advance (D16).
     */
    public function up(): void
    {
        Schema::create('fee_payment_lines', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_payment_id', 'fee_payments');
            $table->tenantForeign('student_id', 'students');
            $table->money('amount', positive: true);

            $table->unique(['school_id', 'fee_payment_id', 'student_id']);
            $table->linesSumTo('fee_payment_id', 'fee_payments', 'amount', ['amount']);

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::table('fee_payment_lines', function (Blueprint $table) {
            $table->dropLinesSumTo('fee_payments');
        });
        Schema::dropIfExists('fee_payment_lines');
    }
};
