<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The API's idempotency keys (ARCHITECTURE 7; Draft): one row per (school, user, key) a state-changing POST was
     * sent with, holding the answer it got, replayed for a retry until expires_at, then pruned daily. The response
     * columns are null only inside the transaction that first runs the request. response_content_type keeps a
     * replayed problem application/problem+json.
     */
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->tenant();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->text('key');
            $table->char('request_hash', 64);
            $table->smallInteger('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->text('response_content_type')->nullable();
            $table->timestampTz('expires_at');
            $table->unique(['school_id', 'user_id', 'key']);
            $table->index(['school_id', 'expires_at']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
