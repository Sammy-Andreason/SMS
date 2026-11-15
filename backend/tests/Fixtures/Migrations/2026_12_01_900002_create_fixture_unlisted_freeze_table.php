<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A canary for the Fact tables guard rail: frozen, but its freeze trigger records no column lists (its comment is
// gone), so the guard rail cannot tell whether a money column is changeable and must report it, not pass it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_unlisted_freeze', function (Blueprint $table) {
            $table->tenant();
            $table->text('status');
            $table->money('amount');
            $table->freezeRows(changeable: ['status']);
        });
        DB::statement('comment on trigger fixture_unlisted_freeze_freeze on fixture_unlisted_freeze is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_unlisted_freeze');
    }
};
