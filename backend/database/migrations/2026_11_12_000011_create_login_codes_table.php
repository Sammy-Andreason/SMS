<?php

use App\Platform\Identity\IdentifierType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No user_id: the person may not have an account yet.
        Schema::create('login_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->enum_check('identifier_type', IdentifierType::class);
            $table->string('identifier_value');
            $table->string('code_hash');
            $table->integer('attempts')->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampsTz();

            $table->index(['identifier_type', 'identifier_value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_codes');
    }
};
