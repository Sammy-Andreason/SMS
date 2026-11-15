<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A delivery's segments and cost are fixed when the Notifier writes it; only its status moves after (the send,
     * or SendSmsDelivery::failed), and the provider's reference, the error and the time sent are each set once. The
     * first freeze listed segments and cost_amount as changeable, which nothing used and the Fact tables guard rail
     * now refuses (a fact's money never changes, Phase A review M8). Re-applying freezeRows replaces the trigger.
     */
    public function up(): void
    {
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->freezeRows(settableOnce: ['provider_ref', 'error', 'sent_at'], changeable: ['status']);
        });
    }

    public function down(): void
    {
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->freezeRows(settableOnce: ['provider_ref', 'error', 'sent_at'], changeable: ['status', 'segments', 'cost_amount']);
        });
    }
};
