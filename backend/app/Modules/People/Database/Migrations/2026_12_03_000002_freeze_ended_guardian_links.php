<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An ended guardian link is history and decides who is a parent (Task 22, ARCHITECTURE 3.12): once ended_at is
     * set, the row never changes again, for any role, so it can never be revived or re-dated (trigger
     * guardian_students_frozen_once_ended_at). Current links change as before; the grants are left as they are.
     */
    public function up(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->freezeOnceSet('ended_at');
        });
    }

    public function down(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->dropFreezeOnceSet('ended_at');
        });
    }
};
