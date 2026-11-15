<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The school's concession types (design 3.2, D11): a list of names. Archived, never deleted. */
    public function up(): void
    {
        Schema::create('fee_concession_types', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->text('system_key')->nullable();
            $table->timestampTz('archived_at')->nullable();

            $table->unique(['school_id', 'name']);
            $table->uniqueWhere('fee_concession_types_school_id_system_key_unique', ['school_id', 'system_key'], 'system_key is not null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_concession_types');
    }
};
