<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Models\FixtureStatus;

// Test-only tables built with the tenancy macros. Only `composer test` migrates this folder.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_parents', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->enum_check('status', FixtureStatus::class)->default(FixtureStatus::Open->value);
        });

        Schema::create('fixture_children', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('parent_id', 'fixture_parents', nullable: true);
            $table->text('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_children');
        Schema::dropIfExists('fixture_parents');
    }
};
