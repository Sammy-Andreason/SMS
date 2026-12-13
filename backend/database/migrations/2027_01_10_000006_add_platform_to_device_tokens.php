<?php

declare(strict_types=1);

use App\Platform\Notifications\DevicePlatform;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The push token endpoint (A8) records the device's platform and app version beside its token (ARCHITECTURE 7),
     * nullable only because the table may already hold rows; the endpoint always writes both. One FCM token belongs to
     * one device row at a time (S120): a unique index on its md5, since a token may be up to 4096 characters, more than
     * a btree entry holds.
     */
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table) {
            $table->enum_check('platform', DevicePlatform::class)->nullable();
            $table->text('app_version')->nullable();
        });

        // Any row already sharing a token keeps only its newest holder (ids are UUIDv7), so the unique index can be built.
        DB::statement('delete from device_tokens d using device_tokens n where d.token = n.token and d.id < n.id');
        DB::statement('create unique index device_tokens_token_unique on device_tokens (md5(token))');
    }

    public function down(): void
    {
        DB::statement('drop index if exists device_tokens_token_unique');

        Schema::table('device_tokens', function (Blueprint $table) {
            $table->dropColumn(['platform', 'app_version']);
        });
    }
};
