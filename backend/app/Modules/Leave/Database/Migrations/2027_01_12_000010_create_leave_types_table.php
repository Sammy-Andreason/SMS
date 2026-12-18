<?php

declare(strict_types=1);

use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\LeaveSystemKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's leave types (plan L1): a name unique in the school whatever its case (`name_key`, T53), paid or not,
     * how its days are counted, and its place in the list. The starting types carry a system key, each once per
     * school, which is also what makes two seeders at once insert them once. Archived, never deleted.
     */
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->text('name_key')->storedAs('lower(name)');
            $table->enum_check('system_key', LeaveSystemKey::class)->nullable();
            $table->boolean('is_paid');
            $table->enum_check('counting', LeaveCounting::class);
            $table->smallInteger('position');
            $table->timestampTz('archived_at')->nullable();

            $table->unique(['school_id', 'name_key']);
            $table->uniqueWhere('leave_types_school_id_system_key_unique', ['school_id', 'system_key'], 'system_key is not null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_types');
    }
};
