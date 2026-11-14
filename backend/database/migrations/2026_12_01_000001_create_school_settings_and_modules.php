<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A school's plain settings and its module switches (ARCHITECTURE "Plain settings" and "Module switches", O26). Both Config, audited.
     *  - school_settings: one row per key a school has saved; a key with no row reads its registered default.
     *  - school_modules: one row per switchable module the school has ever switched on. enabled_at null is a module
     *    switched off; no row is one never switched on (ruling R2 tells the two apart).
     */
    public function up(): void
    {
        Schema::create('school_settings', function (Blueprint $table) {
            $table->tenant();
            $table->text('key');
            $table->jsonb('value');
            $table->unique(['school_id', 'key']);
        });

        Schema::create('school_modules', function (Blueprint $table) {
            $table->tenant();
            $table->text('module_key');
            $table->timestampTz('enabled_at')->nullable();
            $table->unique(['school_id', 'module_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_modules');
        Schema::dropIfExists('school_settings');
    }
};
