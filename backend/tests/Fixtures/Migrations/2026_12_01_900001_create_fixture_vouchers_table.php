<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Test-only tables for the approvals and the insert-only and freeze macros (fees plan A5):
//  - fixture_vouchers: an approvable document with an amount, the guard's and the approvals dataset's fixture;
//  - fixture_decided_refunds: approvable and frozen once paid, with an exit to void;
//  - fixture_insert_only: insertOnly();
//  - fixture_frozen: freezeRows() with settable-once void columns and a changeable status;
//  - fixture_frozen_when: freezeRows() only once a row is published;
//  - fixture_frozen_exit: freezeRows() once paid, whose status may leave only to void, where it stays;
//  - fixture_frozen_kind: frozen by another column (kind), with an exit on its nullable status;
//  - fixture_loose_facts, fixture_revoked_facts and fixture_loose_money: canaries the Fact tables guard rail must report.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_vouchers', function (Blueprint $table) {
            $table->tenant();
            $table->text('description');
            $table->money('amount', positive: true);
            // The decision covers the amount; the description stays correctable after it.
            $table->approvable(decides: ['amount']);
        });

        // An approvable document frozen once paid, whose status may then move only to void (as fee_refunds, C10b).
        Schema::create('fixture_decided_refunds', function (Blueprint $table) {
            $table->tenant();
            $table->money('amount', positive: true);
            $table->text('status');
            $table->timestampTz('voided_at')->nullable();
            $table->approvable(decides: ['amount']);
            $table->freezeRows(settableOnce: ['voided_at'], changeable: ['status'], when: "old.status = 'paid'", exitTo: ['status' => ['void']]);
        });

        Schema::create('fixture_insert_only', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
        });
        Schema::table('fixture_insert_only', function (Blueprint $table) {
            $table->insertOnly();
        });

        Schema::create('fixture_frozen', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
            $table->text('status');
            $table->text('receipt_ref')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->freezeRows(settableOnce: ['receipt_ref', 'voided_at'], changeable: ['status']);
        });

        Schema::create('fixture_frozen_when', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
            // Nullable, to show a null condition freezes the row (fail closed).
            $table->text('status')->nullable();
            $table->freezeRows(changeable: ['status'], when: "old.status = 'published'");
        });

        Schema::create('fixture_frozen_exit', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
            $table->text('status');
            $table->freezeRows(changeable: ['status'], when: "old.status = 'paid'", exitTo: ['status' => ['void']]);
        });

        Schema::create('fixture_frozen_kind', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
            $table->text('kind');
            $table->text('status')->nullable();
            $table->freezeRows(changeable: ['status'], when: "old.kind = 'posted'", exitTo: ['status' => ['void']]);
        });

        // A frozen Fact whose amount is changeable: the Fact tables guard rail reports it.
        Schema::create('fixture_loose_money', function (Blueprint $table) {
            $table->tenant();
            $table->text('status');
            $table->money('amount');
            $table->freezeRows(changeable: ['status', 'amount']);
        });

        Schema::create('fixture_loose_facts', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
        });

        // The second canary: grants revoked by hand, as before insertOnly() existed, but no trigger.
        Schema::create('fixture_revoked_facts', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
        });
        DB::statement('revoke update, delete, truncate on fixture_revoked_facts from sms_app');
    }

    public function down(): void
    {
        foreach (['fixture_revoked_facts', 'fixture_loose_facts', 'fixture_loose_money', 'fixture_frozen_kind', 'fixture_frozen_exit', 'fixture_frozen_when', 'fixture_frozen', 'fixture_insert_only', 'fixture_decided_refunds', 'fixture_vouchers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
