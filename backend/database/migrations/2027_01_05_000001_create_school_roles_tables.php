<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A school's own staff roles and what each may do (school roles design). Both Config, audited.
     *  - school_roles: built_in is the Role key of one of the five built-in roles, null for a role the school made.
     *    One built-in of each key per school; any number of custom ones (NULLs are distinct). Names are unique per
     *    school whatever their case. built_in never changes: the last-admin rule, the locked ticks and the delete
     *    refusal all hang on it.
     *  - school_role_permissions: the school's decision for one role and permission. granted true holds it; false
     *    records that the school took it away (the sync reads it). No row means never decided.
     */
    public function up(): void
    {
        Schema::create('school_roles', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->text('description')->nullable();
            $table->enum_check('built_in', Role::class, 'staff')->nullable();
            $table->unique(['school_id', 'built_in']);
            $table->immutableColumns(['built_in']);
        });

        // An expression index has no Blueprint form: "Editor" and "editor" clash in the database too.
        DB::statement('create unique index school_roles_name_unique on school_roles (school_id, lower(name))');

        Schema::create('school_role_permissions', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('role_id', 'school_roles');
            $table->text('permission');
            $table->boolean('granted');
            $table->unique(['school_id', 'role_id', 'permission']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_role_permissions');
        Schema::dropIfExists('school_roles');
    }
};
