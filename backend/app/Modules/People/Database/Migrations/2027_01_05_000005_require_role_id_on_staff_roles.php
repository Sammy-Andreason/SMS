<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every staff role row now names its school role (000004 filled them): role_id is required and unique per staff
     * member. The legacy role column stays, kept in step by the model, and is null for a custom role.
     */
    public function up(): void
    {
        Schema::table('staff_roles', function (Blueprint $table) {
            $table->uuid('role_id')->nullable(false)->change();
            $table->text('role')->nullable()->change();
            $table->unique(['school_id', 'staff_id', 'role_id']);
        });

        // A ->change() that does not restate the comment writes `comment ... is NULL`, which would drop the
        // enum_check comment SchemaInspector reads. Rebuilt in its own call, so it runs after the change.
        Schema::table('staff_roles', fn (Blueprint $table) => $table->replaceEnumCheck('role', Role::class, 'staff'));
    }

    public function down(): void
    {
        Schema::table('staff_roles', function (Blueprint $table) {
            $table->dropUnique(['school_id', 'staff_id', 'role_id']);
            $table->text('role')->nullable(false)->change();
            $table->uuid('role_id')->nullable()->change();
        });

        Schema::table('staff_roles', fn (Blueprint $table) => $table->replaceEnumCheck('role', Role::class, 'staff'));
    }
};
