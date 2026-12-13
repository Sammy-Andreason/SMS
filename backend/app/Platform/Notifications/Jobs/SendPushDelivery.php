<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Jobs;

use App\Platform\Notifications\Channel;
use App\Platform\Notifications\Channels\LostDelivery;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\Push\PushMessage;
use App\Platform\Notifications\Push\PushResult;
use App\Platform\Notifications\Push\PushTransport;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends one queued push delivery (to_value: the device_tokens row). Queued by Notifier::notify() after its
 * transaction commits. It carries only the delivery and the record ids, so it is not encrypted. The delivery stays
 * locked while it sends, so a second run finds it no longer queued and sends nothing.
 *
 * Sent marks the delivery sent; TokenGone marks it failed and deletes the device token; Failed marks it failed. Either
 * error is the PushResult's value. A device token already gone (the device signed out) fails the delivery with
 * `token_gone` and sends nothing. Not reaching the service throws, and the job is tried again.
 */
final class SendPushDelivery extends SchoolJob
{
    /** A push sent twice is a nuisance, never harm: a send that could not reach the service is tried again. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public function __construct(public readonly string $deliveryId, public readonly ?string $recordId)
    {
        parent::__construct();
        $this->onQueue(Queues::NOTIFICATIONS);
    }

    public function handle(PushTransport $transport, SchoolClock $clock): void
    {
        DB::transaction(function () use ($transport, $clock): void {
            $delivery = NotificationDelivery::query()->whereKey($this->deliveryId)->lockForUpdate()->first();

            if ($delivery === null || $delivery->channel !== Channel::Push || $delivery->status !== DeliveryStatus::Queued) {
                return;
            }

            $device = DeviceToken::query()->find($delivery->to_value);
            $result = $device === null
                ? PushResult::TokenGone
                : $transport->send(new PushMessage($delivery->type, $delivery->school_id, $this->recordId), $device->token);

            if ($result === PushResult::Sent) {
                $delivery->status = DeliveryStatus::Sent;
                $delivery->sent_at = Carbon::instance($clock->now());
            } else {
                $delivery->status = DeliveryStatus::Failed;
                $delivery->error = $result->value;
            }

            // Only UNREGISTERED drops the token: INVALID_ARGUMENT may be a bad payload, not a dead token (S10).
            if ($result === PushResult::TokenGone) {
                $device?->delete();
            }

            $delivery->save();
        });
    }

    /**
     * Every try failed to reach the service (or the job died): a delivery still queued is marked failed, error
     * `unknown`. Called by the worker outside the job's middleware, so the school is switched to here.
     */
    public function failed(?Throwable $e): void
    {
        $school = School::query()->find($this->schoolId);
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, fn () => LostDelivery::mark($this->deliveryId, Channel::Push));
    }
}
