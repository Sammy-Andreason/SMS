<?php

declare(strict_types=1);

use App\Modules\People\StudentStatus;
use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Only the columns identity needs; Task 11 extends the table. Contacts are stored normalised. */
    public function up(): void
    {
        Schema::create('students', function (Blueprint $table) {
            $table->tenant();
            $table->text('first_name');
            $table->text('last_name');
            $table->text('email')->nullable();
            $table->text('phone')->nullable();
            // A student takes part in login matching only when the school switches this on (PRD 6.2).
            $table->boolean('login_enabled')->default(false);
            $table->enum_check('status', StudentStatus::class)->default(StudentStatus::Active->value);

            // Cross-school contact lookups by the identity definer functions (schema allow-list).
            $table->index('email');
            $table->index('phone');
        });

        DefinerFunctions::allowLookup('students');
    }

    public function down(): void
    {
        Schema::dropIfExists('students');
    }
};
