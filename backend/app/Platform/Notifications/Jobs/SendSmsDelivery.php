<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Jobs;

use App\Platform\Notifications\Channels\SmsChannel;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;

/**
 * Sends one queued SMS delivery. Queued by the Notifier after its transaction commits. Encrypted in the queue table,
 * because it carries the text, which the delivery row does not keep. Safe to run twice (SmsChannel::deliver).
 */
final class SendSmsDelivery extends SchoolJob implements ShouldBeEncrypted
{
    /** A failed send is recorded on the delivery, not retried: the gateway may already have sent it. */
    public int $tries = 1;

    public function __construct(public readonly string $deliveryId, public readonly string $text)
    {
        parent::__construct();
        $this->onQueue(Queues::NOTIFICATIONS);
    }

    public function handle(SmsChannel $sms): void
    {
        $sms->deliver($this->deliveryId, $this->text);
    }
}
