<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Identity\BoundUsers;
use App\Platform\Identity\SubjectKind;
use App\Platform\Money\Money;
use App\Platform\Notifications\Channels\SmsChannel;
use App\Platform\Notifications\Jobs\SendEmailDelivery;
use App\Platform\Notifications\Jobs\SendPushDelivery;
use App\Platform\Notifications\Jobs\SendSmsDelivery;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one way a school sends a notification (ARCHITECTURE 8.3). Modules never reach a channel, or the SmsSender,
 * themselves. Login codes are not notifications: Identity sends them, metered to the platform, never to a school.
 *
 * SMS is send() (metered and capped) and email is email() (neither). The app's notices are notify(): inbox, push
 * and email in one call, by the channels the type names. Each method refuses a type whose manifest does not name
 * its channel.
 */
final readonly class Notifier
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private SmsUsage $usage,
        private SmsChannel $sms,
        private BoundUsers $bound,
    ) {}

    /**
     * Whether an SMS can be sent: a gateway is set up (SmsChannel::gatewayReady()). Without one, send() refuses an SMS
     * with SmsGatewayMissing, writing nothing; a caller asks this first (the reminder run, its screen).
     */
    public function smsReady(): bool
    {
        return $this->sms->gatewayReady();
    }

    /**
     * Sends $text to $to as the registered $type, in the current school. Within the caller's transaction, if any: the
     * delivery is written and the school metered in it, and the SMS is queued only once it commits, so a rolled-back
     * caller sends and counts nothing.
     *
     * Before an SMS the school's cap is checked (D31): a text that would pass it is not sent; its `skipped_cap`
     * delivery is written and SmsCapReached thrown, so the caller can stop for the month. That delivery is kept only
     * if the caller's transaction commits: catch SmsCapReached inside it (SmsCapReached).
     *
     * With no SMS gateway set up, SmsGatewayMissing is thrown before anything is written (smsReady()).
     *
     * @throws SmsCapReached
     * @throws SmsGatewayMissing
     */
    public function send(string $type, Recipient $to, string $text): NotificationDelivery
    {
        $this->current->require();
        $notification = NotificationType::named($type);

        if (! $notification->uses(Channel::Sms)) {
            throw new LogicException("The notification type [{$type}] does not name the SMS channel.");
        }

        if ($to->phone === null) {
            throw new LogicException("The [{$to->kind}] recipient has no phone for an SMS; the sending module checks first.");
        }

        if (trim($text) === '') {
            throw new LogicException('A notification needs a text.');
        }

        if (! $this->sms->gatewayReady()) {
            throw new SmsGatewayMissing;
        }

        $segments = $this->sms->segments($text);
        $cost = $this->sms->cost($segments);
        $at = $this->clock->now();

        [$delivery, $capped] = DB::transaction(function () use ($type, $to, $text, $segments, $cost, $at): array {
            // One statement meters the send within the cap, locking the month's row (SmsUsage::METER).
            $capped = ! $this->usage->record($segments, $cost, $at, $this->usage->cap());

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

    /**
     * Emails $text to $to as the registered $type, in the current school, under $subject: a fixed line the caller
     * writes, never text a visitor typed (NoticeMail sets no other header from the caller). Within the caller's
     * transaction, if any: the delivery (cost 0, one segment) is written in it and the email queued only once it
     * commits, so a rolled-back caller sends nothing. Email is not metered and never capped.
     */
    public function email(string $type, Recipient $to, string $subject, string $text): NotificationDelivery
    {
        $this->current->require();
        $notification = NotificationType::named($type);

        if (! $notification->uses(Channel::Email)) {
            throw new LogicException("The notification type [{$type}] does not name the email channel.");
        }

        if ($to->email === null) {
            throw new LogicException("The [{$to->kind}] recipient has no email; the sending module checks first.");
        }

        if (trim($subject) === '' || preg_match('/[\r\n]/', $subject) === 1) {
            throw new LogicException('An email notice needs a subject of one line.');
        }

        if (trim($text) === '') {
            throw new LogicException('A notification needs a text.');
        }

        $at = $this->clock->now();

        return DB::transaction(function () use ($type, $to, $subject, $text, $at): NotificationDelivery {
            $delivery = NotificationDelivery::query()->create([
                'type' => $type,
                'channel' => Channel::Email,
                'recipient_kind' => $to->kind,
                'recipient_id' => $to->id,
                'to_value' => $to->email,
                'status' => DeliveryStatus::Queued,
                'segments' => 1,
                'cost_amount' => Money::zero(),
                'created_at' => $at,
                'updated_at' => $at,
            ]);

            SendEmailDelivery::dispatch($delivery->id, $subject, $text);

            return $delivery;
        });
    }

    /**
     * Tells the record $to (a guardian, staff member or student) about $notice as the registered $type, in the current
     * school, by the channels the type names, within the caller's transaction, if any:
     *  - inbox: one `notifications` row for the record;
     *  - push: one queued delivery per push token of each user bound to the record here (BoundUsers), each sent by
     *    SendPushDelivery once the transaction commits, carrying only the type, the school and $notice->targetId
     *    (S9). A record with no login gets no push and no error;
     *  - email: when $to has an email, email() with the notice's fixed subject and its title and body as the text.
     * A type naming SMS is refused (send() sends SMS), and so is an email type whose notice has no one-line subject.
     * Everything is checked before anything is written.
     */
    public function notify(string $type, Recipient $to, AppNotice $notice): void
    {
        $this->current->require();
        $notification = NotificationType::named($type);

        if ($notification->uses(Channel::Sms)) {
            throw new LogicException("The notification type [{$type}] names the sms channel; notify() sends no SMS (use send()).");
        }

        $kind = SubjectKind::tryFrom($to->kind);
        if ($kind === null && ($notification->uses(Channel::Inbox) || $notification->uses(Channel::Push))) {
            throw new LogicException("An inbox notice goes to a guardian, staff or student record, not a [{$to->kind}].");
        }

        if (trim($notice->title) === '' || trim($notice->body) === '') {
            throw new LogicException('A notice needs a title and a body.');
        }

        $subject = $notice->emailSubject;
        if ($notification->uses(Channel::Email) && ($subject === null || trim($subject) === '' || preg_match('/[\r\n]/', $subject) === 1)) {
            throw new LogicException("The notification type [{$type}] names email, so its notice needs a subject of one line.");
        }

        DB::transaction(function () use ($type, $notification, $kind, $to, $notice, $subject): void {
            if ($kind !== null && $notification->uses(Channel::Inbox)) {
                InboxNotification::query()->create([
                    'type' => $type,
                    'recipient_kind' => $kind,
                    'recipient_id' => $to->id,
                    'title' => $notice->title,
                    'body' => $notice->body,
                    'target_kind' => $notice->targetKind,
                    'target_id' => $notice->targetId,
                    'student_id' => $notice->studentId,
                ]);
            }

            if ($kind !== null && $notification->uses(Channel::Push)) {
                $this->queuePushes($type, $kind, $to, $notice->targetId);
            }

            if ($subject !== null && $to->email !== null && $notification->uses(Channel::Email)) {
                $this->email($type, $to, $subject, $notice->title."\n\n".$notice->body);
            }
        });
    }

    /** One queued push delivery per device of each user bound to the record, cost 0, sent after commit. */
    private function queuePushes(string $type, SubjectKind $kind, Recipient $to, ?string $recordId): void
    {
        $users = $this->bound->of($kind, $to->id);
        if ($users === []) {
            return;
        }

        $at = $this->clock->now();
        $devices = DeviceToken::query()->whereIn('user_id', $users)->orderBy('id')->pluck('id');

        foreach ($devices as $deviceId) {
            $delivery = NotificationDelivery::query()->create([
                'type' => $type,
                'channel' => Channel::Push,
                'recipient_kind' => $to->kind,
                'recipient_id' => $to->id,
                'to_value' => $deviceId,
                'status' => DeliveryStatus::Queued,
                'segments' => 1,
                'cost_amount' => Money::zero(),
                'created_at' => $at,
                'updated_at' => $at,
            ]);

            SendPushDelivery::dispatch($delivery->id, $recordId);
        }
    }
}
