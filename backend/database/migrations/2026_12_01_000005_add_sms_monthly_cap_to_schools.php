<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's monthly SMS cap, set by the platform owner (fees design A8; ruling R3). Null is the default rate:
     * config('sms.default_cap_per_active_student') x the school's active students, worked out at each send.
     */
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->integer('sms_monthly_cap')->nullable();
            $table->checkConstraint('sms_monthly_cap_check', 'sms_monthly_cap >= 0');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropCheckConstraint('sms_monthly_cap_check');
            $table->dropColumn('sms_monthly_cap');
        });
    }
};
