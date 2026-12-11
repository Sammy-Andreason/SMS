<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Channels;

use App\Platform\Notifications\Channel;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Models\NotificationDelivery;
use Illuminate\Support\Facades\DB;

/**
 * A delivery whose job died without an outcome (SmsChannel::markLost, EmailChannel::markLost): whether the gateway or
 * the mailer sent it is not known, so a still-queued one is marked failed with error ERROR. Any other is left as it is.
 */
final class LostDelivery
{
    public const string ERROR = 'unknown';

    /** Marks the delivery failed with ERROR if it is still queued (and, given $channel, on that channel). */
    public static function mark(string $deliveryId, ?Channel $channel = null): void
    {
        DB::transaction(function () use ($deliveryId, $channel): void {
            $delivery = NotificationDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery?->status === DeliveryStatus::Queued && ($channel === null || $delivery->channel === $channel)) {
                $delivery->status = DeliveryStatus::Failed;
                $delivery->error = self::ERROR;
                $delivery->save();
            }
        });
    }
}
