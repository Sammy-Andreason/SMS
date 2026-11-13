<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The school-owned roles of a staff member (ARCHITECTURE 3.12; replaces memberships). Staff roles only. */
    public function up(): void
    {
        Schema::create('staff_roles', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->enum_check('role', Role::class, 'staff');
            $table->unique(['school_id', 'staff_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_roles');
    }
};
