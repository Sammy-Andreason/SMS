<?php

declare(strict_types=1);

use App\Platform\Notifications\Channel;
use App\Platform\Notifications\DeliveryStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The notification log and the school's SMS meter (ARCHITECTURE 8.3; fees design 3.17).
     *  - notification_deliveries: one row per message the Notifier sent or skipped. A Fact and a log table (no foreign
     *    key points at it). The text is not kept: it travels, encrypted, in the SendSmsDelivery job. A row is frozen
     *    once written but for its status, segments and cost (moved by the send) and the provider's reference, the
     *    error and the time sent (each set once).
     *  - sms_usage_monthly: per school and local month, the SMS segments metered and what they cost. No model: SmsUsage
     *    writes it in the send transaction, and rebuilds it from the deliveries.
     */
    public function up(): void
    {
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->tenant();
            $table->text('type');
            $table->enum_check('channel', Channel::class);
            $table->text('recipient_kind');
            $table->uuid('recipient_id')->nullable();
            $table->text('to_value');
            $table->enum_check('status', DeliveryStatus::class)->default(DeliveryStatus::Queued->value);
            $table->integer('segments')->default(1);
            $table->text('provider_ref')->nullable();
            $table->money('cost_amount')->default(0);
            $table->text('error')->nullable();
            $table->timestampTz('sent_at')->nullable();

            // SmsUsage::rebuild() sums a channel's deliveries over a month.
            $table->index(['school_id', 'channel', 'created_at']);
            $table->checkConstraint('segments_check', 'segments >= 1');
            $table->freezeRows(settableOnce: ['provider_ref', 'error', 'sent_at'], changeable: ['status', 'segments', 'cost_amount']);
        });

        Schema::create('sms_usage_monthly', function (Blueprint $table) {
            $table->tenant();
            $table->date('month');
            $table->integer('count')->default(0);
            $table->money('cost_amount')->default(0);
            $table->unique(['school_id', 'month']);
            $table->checkConstraint('count_check', 'count >= 0');
            $table->checkConstraint('month_check', "month = date_trunc('month', month)::date");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_usage_monthly');
        Schema::dropIfExists('notification_deliveries');
    }
};
