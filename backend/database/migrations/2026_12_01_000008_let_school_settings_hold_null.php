<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A nullable setting (SettingDefinition::$nullable) may be cleared back to "not set", stored as SQL null: the
     * model's json cast leaves a null as null, never the JSON literal. Only SaveSetting writes, and it lets null
     * through for a nullable setting alone.
     */
    public function up(): void
    {
        Schema::table('school_settings', function (Blueprint $table) {
            $table->jsonb('value')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('school_settings', function (Blueprint $table) {
            $table->jsonb('value')->nullable(false)->change();
        });
    }
};
