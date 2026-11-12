<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Only the columns identity needs; Task 11 extends the table. Contacts are stored normalised. */
    public function up(): void
    {
        Schema::create('guardians', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->text('email')->nullable();
            $table->text('phone')->nullable();

            // Cross-school contact lookups by the identity definer functions (schema allow-list).
            $table->index('email');
            $table->index('phone');
        });

        DefinerFunctions::allowLookup('guardians');
    }

    public function down(): void
    {
        Schema::dropIfExists('guardians');
    }
};
