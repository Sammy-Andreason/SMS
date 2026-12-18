<?php

declare(strict_types=1);

use App\Modules\School\ClosedFor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who a closure is for (staff working calendar, design 2026-12-18): everyone, or students only. Every closure
     * already there becomes "everyone", which is what it has meant until now.
     */
    public function up(): void
    {
        Schema::table('school_closures', function (Blueprint $table) {
            $table->enum_check('closed_for', ClosedFor::class)->default(ClosedFor::Everyone->value);
        });
    }

    public function down(): void
    {
        Schema::table('school_closures', function (Blueprint $table) {
            $table->dropColumn('closed_for');
        });
    }
};
