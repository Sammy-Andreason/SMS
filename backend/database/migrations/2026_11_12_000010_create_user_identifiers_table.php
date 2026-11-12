<?php

use App\Platform\Identity\IdentifierType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_identifiers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->enum_check('type', IdentifierType::class);
            $table->string('value');
            $table->timestampTz('verified_at')->nullable();
            $table->timestampsTz();

            $table->unique(['type', 'value']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_identifiers');
    }
};
