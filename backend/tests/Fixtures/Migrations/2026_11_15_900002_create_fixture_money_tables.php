<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only tables for the money column (fees plan A2): one made with the money macro, and a canary whose bare
// `amount` column is not bigint (check 4, N8).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_money', function (Blueprint $table) {
            $table->tenant();
            $table->money('amount');
            $table->money('paid_amount', positive: true);
            $table->money('refund_amount', nullable: true);
        });

        Schema::create('fixture_bad_amount', function (Blueprint $table) {
            $table->tenant();
            $table->integer('amount');
            $table->bigInteger('ok_amount');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_bad_amount');
        Schema::dropIfExists('fixture_money');
    }
};
