<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The database backs what the Actions already do (school roles phase end, minors T1-m1 and T1-m2):
     *  - a permission row is one role's decision on one key for life: role_id and permission never change, only granted;
     *  - a role's name is never blank (SaveSchoolRole trims and refuses a blank one first).
     * Additive only: nothing is dropped, and the existing rows already pass both.
     */
    public function up(): void
    {
        Schema::table('school_role_permissions', function (Blueprint $table) {
            $table->immutableColumns(['role_id', 'permission']);
        });

        Schema::table('school_roles', function (Blueprint $table) {
            $table->checkConstraint('name_not_blank', "btrim(name) <> ''");
        });
    }

    public function down(): void
    {
        Schema::table('school_roles', function (Blueprint $table) {
            $table->dropCheckConstraint('name_not_blank');
        });

        Schema::table('school_role_permissions', function (Blueprint $table) {
            $table->dropImmutableColumns();
        });
    }
};
