<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The school's own staff number (unique within the school when set) and joining date. */
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->text('staff_no')->nullable();
            $table->date('joined_on')->nullable();
            $table->unique(['school_id', 'staff_no']);
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropUnique(['school_id', 'staff_no']);
            $table->dropColumn(['staff_no', 'joined_on']);
        });
    }
};
