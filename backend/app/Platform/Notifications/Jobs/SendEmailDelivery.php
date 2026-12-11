<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Jobs;

use App\Platform\Notifications\Channels\EmailChannel;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Throwable;

/**
 * Sends one queued email delivery. Queued by the Notifier after its transaction commits. Encrypted in the queue
 * table, because it carries the subject and the text, which the delivery row does not keep. Safe to run twice
 * (EmailChannel::deliver).
 */
final class SendEmailDelivery extends SchoolJob implements ShouldBeEncrypted
{
    /** A failed send is recorded on the delivery, not retried: the mailer may already have sent it. */
    public int $tries = 1;

    public function __construct(public readonly string $deliveryId, public readonly string $subject, public readonly string $text)
    {
        parent::__construct();
        $this->onQueue(Queues::NOTIFICATIONS);
    }

    public function handle(EmailChannel $email): void
    {
        $email->deliver($this->deliveryId, $this->subject, $this->text);
    }

    /**
     * The job died before deliver() recorded an outcome: a delivery still queued is marked failed, error `unknown`,
     * so it never stays queued for ever. Called by the worker outside the job's middleware, so the school is switched
     * to here.
     */
    public function failed(?Throwable $e): void
    {
        $school = School::query()->find($this->schoolId);
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, fn () => app(EmailChannel::class)->markLost($this->deliveryId));
    }
}
