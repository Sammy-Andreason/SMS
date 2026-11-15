<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A canary for the approvable money guard rail (Phase B review M14): an approvable document whose decision does not
// cover its money (decides lists only the note), so a decided amount could still change. The guard rail must report it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_loose_decisions', function (Blueprint $table) {
            $table->tenant();
            $table->text('note');
            $table->money('amount', positive: true);
            $table->money('fee_amount');
            $table->approvable(decides: ['note', 'fee_amount']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_loose_decisions');
    }
};
