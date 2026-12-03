<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Channels;

use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Money\Money;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\SmsDeliveryFailed;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The SMS channel: what a text costs in segments and money, and its delivery through the SmsSender. Only the
 * Notifier's job sends; nothing else in a school reaches the SmsSender (architecture test).
 *
 * The SmsSender is resolved when a text is sent, not when the channel is built (phase C review I5): in production
 * with no gateway driver the binding refuses, and a caller that only counts segments, or asks gatewayReady() first,
 * still works.
 */
final readonly class SmsChannel
{
    /** The GSM 03.38 default alphabet: a text of these alone is sent 7-bit. */
    private const string GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** The GSM extension table: each takes two places (an escape and the character). */
    private const string GSM_EXTENDED = "^{}\\[~]|€\f";

    /** The error of a delivery whose job died without an outcome: whether the gateway sent it is not known. */
    public const string LOST = 'unknown';

    public function __construct(private Container $container, private SchoolClock $clock) {}

    /** Whether an SMS gateway is set up: the SmsSender binding gives a sender (production refuses the log driver). */
    public function gatewayReady(): bool
    {
        try {
            $this->container->make(SmsSender::class);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /** How many segments the text is sent in: 160 GSM places in one (153 each once split), else 70 characters (67). */
    public function segments(string $text): int
    {
        $places = 0;
        $gsm = true;

        foreach (mb_str_split($text) as $character) {
            if (str_contains(self::GSM_BASIC, $character)) {
                $places++;
            } elseif (str_contains(self::GSM_EXTENDED, $character)) {
                $places += 2;
            } else {
                $gsm = false;
                break;
            }
        }

        [$length, $single, $part] = $gsm ? [$places, 160, 153] : [mb_strlen($text), 70, 67];

        return $length <= $single ? 1 : (int) ceil($length / $part);
    }

    public function cost(int $segments): Money
    {
        $perSegment = config('sms.segment_cost_amount');

        if (! is_int($perSegment) || $perSegment < 0) {
            throw new LogicException('sms.segment_cost_amount must be a whole number of chhetrum, 0 or more.');
        }

        return Money::chhetrum($perSegment)->times($segments);
    }

    /**
     * Sends a queued delivery's text and records the outcome. The row stays locked while it sends, so a second
     * worker given the same delivery waits, then finds it no longer queued and sends nothing. A sender's error (or no
     * gateway to send through) marks the delivery failed with the error's class; what is reported is SmsDeliveryFailed,
     * which names only the delivery and that class, never the gateway's message or trace (they may hold the number
     * or the text).
     */
    public function deliver(string $deliveryId, string $text): void
    {
        $failure = DB::transaction(function () use ($deliveryId, $text): ?SmsDeliveryFailed {
            $delivery = NotificationDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery === null || $delivery->status !== DeliveryStatus::Queued) {
                return null;
            }

            try {
                $this->container->make(SmsSender::class)->send($delivery->to_value, $text);
            } catch (Throwable $e) {
                $delivery->status = DeliveryStatus::Failed;
                $delivery->error = $e::class;
                $delivery->save();

                return SmsDeliveryFailed::for($delivery->id, $e);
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

    /** Marks a delivery that is still queued failed with error LOST (its job died); any other is left as it is. */
    public function markLost(string $deliveryId): void
    {
        DB::transaction(function () use ($deliveryId): void {
            $delivery = NotificationDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery?->status === DeliveryStatus::Queued) {
                $delivery->status = DeliveryStatus::Failed;
                $delivery->error = self::LOST;
                $delivery->save();
            }
        });
    }
}
