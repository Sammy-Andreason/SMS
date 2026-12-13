<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The app's push tokens (global, in GlobalTables::ALL: a device belongs to a user, not a school). One per user and
     * device (S11): device_id is the name of the device's Sanctum token, so signing the device out deletes its push
     * token. Written by the push token endpoint (A8), last_seen_at touched on each registration; a token FCM answers
     * UNREGISTERED is deleted by SendPushDelivery.
     */
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('device_id');
            $table->text('token');
            $table->timestampTz('last_seen_at');
            $table->timestampsTz();

            $table->unique(['user_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
