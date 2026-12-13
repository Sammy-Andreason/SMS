<?php

declare(strict_types=1);

use App\Platform\Notifications\Channel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** notification_deliveries.channel also takes `inbox` and `push` (Channel gained both, plan task A3). */
    public function up(): void
    {
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->replaceEnumCheck('channel', Channel::class);
        });
    }

    /** Left wide: narrowing the CHECK would fail once an inbox or push row exists, and a wider CHECK refuses nothing old. */
    public function down(): void {}
};
