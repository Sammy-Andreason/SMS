<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The permanent classes of a school (ELC, PP, I to XII). Position is the display order. */
    public function up(): void
    {
        Schema::create('classes', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->integer('position');
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['school_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('classes');
    }
};
