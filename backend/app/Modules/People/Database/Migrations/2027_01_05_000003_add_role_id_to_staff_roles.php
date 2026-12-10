<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school role a staff member holds (school roles plan, Task 3). Nullable until the next migration has filled
     * it for every existing row; 000005 then requires it.
     */
    public function up(): void
    {
        Schema::table('staff_roles', function (Blueprint $table) {
            $table->tenantForeign('role_id', 'school_roles', nullable: true);
        });
    }

    public function down(): void
    {
        Schema::table('staff_roles', function (Blueprint $table) {
            $table->dropForeign(['school_id', 'role_id']);
            $table->dropIndex(['school_id', 'role_id']);
            $table->dropColumn('role_id');
        });
    }
};
