<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only tables for the approvals and the insert-only and freeze macros (fees plan A5):
//  - fixture_vouchers: an approvable document with an amount, the guard's and the approvals dataset's fixture;
//  - fixture_insert_only: insertOnly();
//  - fixture_frozen: freezeRows() with settable-once void columns and a changeable status;
//  - fixture_frozen_when: freezeRows() only once a row is published;
//  - fixture_loose_facts: the canary, a Fact table with neither (the Fact tables guard rail must report it).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_vouchers', function (Blueprint $table) {
            $table->tenant();
            $table->text('description');
            $table->money('amount', positive: true);
            $table->approvable();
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

        Schema::create('fixture_loose_facts', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
        });
    }

    public function down(): void
    {
        foreach (['fixture_loose_facts', 'fixture_frozen_when', 'fixture_frozen', 'fixture_insert_only', 'fixture_vouchers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
