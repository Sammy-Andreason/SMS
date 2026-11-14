<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When an import not committed within ExpireStudentImports::DAYS was expired (rows purged, status failed). Null
     * for every other import, so the daily run finds each one once.
     */
    public function up(): void
    {
        Schema::table('student_imports', function (Blueprint $table) {
            $table->timestampTz('expired_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('student_imports', function (Blueprint $table) {
            $table->dropColumn('expired_at');
        });
    }
};
