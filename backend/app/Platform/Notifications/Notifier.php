<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Money\Money;
use App\Platform\Notifications\Channels\SmsChannel;
use App\Platform\Notifications\Jobs\SendSmsDelivery;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one way a school sends a notification (ARCHITECTURE 8.3). Modules never reach a channel, or the SmsSender,
 * themselves. Login codes are not notifications: Identity sends them, metered to the platform, never to a school.
 *
 * Stage 1 builds the SMS channel only. Email (and push, with the app) join later; a type whose channels hold none
 * that is built is refused.
 */
final readonly class Notifier
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private SmsUsage $usage,
        private SmsChannel $sms,
    ) {}

    /**
     * Sends $text to $to as the registered $type, in the current school. Within the caller's transaction, if any: the
     * delivery is written and the school metered in it, and the SMS is queued only once it commits, so a rolled-back
     * caller sends and counts nothing.
     *
     * Before an SMS the school's cap is checked (D31): a text that would pass it is not sent; its `skipped_cap`
     * delivery is written and SmsCapReached thrown, so the caller can stop for the month. That delivery is kept only
     * if the caller's transaction commits: catch SmsCapReached inside it (SmsCapReached).
     *
     * @param  array<string, mixed>  $meta  the caller's context for the message; not stored (the delivery keeps no
     *                                      text or content) and unused by the SMS channel
     *
     * @throws SmsCapReached
     */
    public function send(string $type, Recipient $to, string $text, array $meta = []): NotificationDelivery
    {
        $this->current->require();
        $notification = NotificationType::named($type);

        if (! $notification->uses(Channel::Sms)) {
            throw new LogicException("The notification type [{$type}] names no channel that is built yet (SMS only, for now).");
        }

        if ($to->phone === null) {
            throw new LogicException("The [{$to->kind}] recipient has no phone for an SMS; the sending module checks first.");
        }

        if (trim($text) === '') {
            throw new LogicException('A notification needs a text.');
        }

        $segments = $this->sms->segments($text);
        $cost = $this->sms->cost($segments);
        $at = $this->clock->now();

        [$delivery, $capped] = DB::transaction(function () use ($type, $to, $text, $segments, $cost, $at): array {
            // Locks the month: the check and the count it allows are one step.
            $capped = $this->usage->lockMonth($at) + $segments > $this->usage->cap();

            $delivery = NotificationDelivery::query()->create([
                'type' => $type,
                'channel' => Channel::Sms,
                'recipient_kind' => $to->kind,
                'recipient_id' => $to->id,
                'to_value' => $to->phone,
                'status' => $capped ? DeliveryStatus::SkippedCap : DeliveryStatus::Queued,
                'segments' => $segments,
                'cost_amount' => $capped ? Money::zero() : $cost,
                // The instant the month is metered by.
                'created_at' => $at,
                'updated_at' => $at,
            ]);

            if (! $capped) {
                $this->usage->record($segments, $cost, $at);
                SendSmsDelivery::dispatch($delivery->id, $text);
            }

            return [$delivery, $capped];
        });

        // Thrown after the Notifier's own transaction (a savepoint, inside a caller's), so the skipped delivery is not
        // rolled back with it. It is kept once the caller's transaction commits (SmsCapReached).
        if ($capped) {
            throw new SmsCapReached($delivery);
        }

        return $delivery;
    }
}
