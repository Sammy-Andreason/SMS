<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Channels;

use App\Platform\Notifications\Channel;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\EmailDeliveryFailed;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The email channel: a queued email delivery sent as a NoticeMail through the configured mailer. Not metered and
 * never capped (unlike SMS, an email costs the school nothing). Only the Notifier's job sends.
 */
final readonly class EmailChannel
{
    /** The error of a delivery whose job died without an outcome: whether the mailer sent it is not known. */
    public const string LOST = 'unknown';

    public function __construct(private SchoolClock $clock) {}

    /**
     * Sends a queued email delivery and records the outcome, as SmsChannel::deliver does: the row stays locked while it
     * sends, so a second worker finds it no longer queued and sends nothing. Only a delivery on the email channel is
     * sent. A mailer's error marks the delivery failed with the error's class; what is reported is EmailDeliveryFailed,
     * which names only the delivery and that class, never the mailer's message (it may hold the address or the text).
     */
    public function deliver(string $deliveryId, string $subject, string $text): void
    {
        $failure = DB::transaction(function () use ($deliveryId, $subject, $text): ?EmailDeliveryFailed {
            $delivery = NotificationDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery === null || $delivery->channel !== Channel::Email || $delivery->status !== DeliveryStatus::Queued) {
                return null;
            }

            try {
                Mail::to($delivery->to_value)->send(new NoticeMail($subject, $text));
            } catch (Throwable $e) {
                $delivery->status = DeliveryStatus::Failed;
                $delivery->error = $e::class;
                $delivery->save();

                return EmailDeliveryFailed::for($delivery->id, $e);
            }

            $delivery->status = DeliveryStatus::Sent;
            $delivery->sent_at = Carbon::instance($this->clock->now());
            $delivery->save();

            return null;
        });

        if ($failure !== null) {
            report($failure);
        }
    }

    /** Marks an email delivery that is still queued failed with error LOST (its job died); any other is left as it is. */
    public function markLost(string $deliveryId): void
    {
        DB::transaction(function () use ($deliveryId): void {
            $delivery = NotificationDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery?->channel === Channel::Email && $delivery->status === DeliveryStatus::Queued) {
                $delivery->status = DeliveryStatus::Failed;
                $delivery->error = self::LOST;
                $delivery->save();
            }
        });
    }
}
