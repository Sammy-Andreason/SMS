<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Jobs\PruneInbox;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Push\FcmTransport;
use App\Platform\Notifications\Push\PushTransport;
use App\Platform\Notifications\Recipient;
use App\Platform\Tenancy\Models\School;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enableNotifications();
    Mail::fake();
});

function notifyAbsence(?string $subject = 'Absence at roll call', ?string $targetId = null): AppNotice
{
    return new AppNotice(
        'Karma Wangmo was absent',
        'Karma Wangmo was marked absent at roll call today.',
        'attendance.day',
        $targetId ?? (string) Str::uuid7(),
        (string) Str::uuid7(),
        $subject,
    );
}

/** A guardian in the current school, and their recipient. */
function notifyGuardian(?string $email = 'pema@example.com'): Recipient
{
    $guardian = Guardian::factory()->create(['email' => $email]);

    return new Recipient('guardian', $guardian->id, email: $guardian->email);
}

/** A push token of $user on a device. */
function notifyDevice(User $user, string $token): DeviceToken
{
    return DeviceToken::factory()->create(['user_id' => $user->id, 'token' => $token]);
}

it('writes one inbox row per recipient record, kept when the caller commits and gone when it rolls back', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $to = notifyGuardian();
        $notice = notifyAbsence();

        DB::transaction(fn () => app(Notifier::class)->notify('notice.alert', $to, $notice));

        $rows = InboxNotification::query()->get();
        expect($rows)->toHaveCount(1);
        $row = $rows->firstOrFail();
        expect($row->type)->toBe('notice.alert')
            ->and($row->recipient_kind)->toBe(SubjectKind::Guardian)
            ->and($row->recipient_id)->toBe($to->id)
            ->and($row->title)->toBe('Karma Wangmo was absent')
            ->and($row->body)->toBe('Karma Wangmo was marked absent at roll call today.')
            ->and($row->target_kind)->toBe('attendance.day')
            ->and($row->target_id)->toBe($notice->targetId)
            ->and($row->student_id)->toBe($notice->studentId)
            ->and($row->read_at)->toBeNull();

        try {
            DB::transaction(function () use ($to): void {
                app(Notifier::class)->notify('notice.alert', $to, notifyAbsence());

                throw new RuntimeException('The caller failed.');
            });
        } catch (RuntimeException) {
        }

        expect(InboxNotification::query()->count())->toBe(1)
            ->and(NotificationDelivery::query()->where('channel', Channel::Email)->count())->toBe(1);
    });
});

it('queues a push to every device of the bound user after commit, carrying only type, school id and record id', function (): void {
    [$a] = twoSchools();

    inSchool($a, function () use ($a): void {
        $to = notifyGuardian();
        $user = bindLogin(SubjectKind::Guardian, $to->id);
        $phone = notifyDevice($user, 'phone-token');
        $tablet = notifyDevice($user, 'tablet-token');
        // Another user's device gets nothing.
        notifyDevice(User::factory()->create(), 'stranger-token');
        $notice = notifyAbsence();

        DB::transaction(function () use ($to, $notice): void {
            app(Notifier::class)->notify('notice.ping', $to, $notice);
            expect(fakePush()->sent())->toBe([]);
        });

        $sent = fakePush()->sent();
        expect(array_column($sent, 'token'))->toEqualCanonicalizing(['phone-token', 'tablet-token']);
        foreach ($sent as $push) {
            expect($push['message']->type)->toBe('notice.ping')
                ->and($push['message']->schoolId)->toBe($a->id)
                ->and($push['message']->recordId)->toBe($notice->targetId);
        }

        $deliveries = NotificationDelivery::query()->where('channel', Channel::Push)->get();
        expect($deliveries)->toHaveCount(2)
            ->and($deliveries->pluck('to_value')->all())->toEqualCanonicalizing([$phone->id, $tablet->id])
            ->and($deliveries->pluck('status')->unique()->all())->toBe([DeliveryStatus::Sent])
            ->and($deliveries->pluck('recipient_id')->unique()->all())->toBe([$to->id])
            ->and($deliveries->every(fn (NotificationDelivery $d): bool => $d->cost_amount->isZero()))->toBeTrue();
    });
});

it('puts no name, mark, amount or note in the push payload', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $to = notifyGuardian();
        notifyDevice(bindLogin(SubjectKind::Guardian, $to->id), 'phone-token');

        app(Notifier::class)->notify('notice.alert', $to, notifyAbsence());

        $sent = fakePush()->sent();
        expect($sent)->toHaveCount(1);
        $message = $sent[0]['message'];
        expect(array_keys($message->data()))->toBe(['type', 'school_id', 'record_id'])
            ->and($message->notification())->toBe(['title' => 'New notice', 'body' => 'Open the app to read it.']);

        $payload = (string) json_encode([$message->data(), $message->notification()]);
        foreach (['Karma', 'Wangmo', 'absent', 'roll call'] as $private) {
            expect(str_contains($payload, $private))->toBeFalse($private);
        }
    });

    // Queued with only the delivery and the record id: the job payload holds no name either.
    config(['queue.default' => 'database']);
    inSchool($a, function (): void {
        $to = notifyGuardian('dorji@example.com');
        notifyDevice(bindLogin(SubjectKind::Guardian, $to->id), 'other-token');
        app(Notifier::class)->notify('notice.ping', $to, notifyAbsence());
    });
    $payloads = dbStrings("select payload from jobs where payload like '%SendPushDelivery%'");
    expect($payloads)->toHaveCount(1)
        ->and(str_contains($payloads[0], 'Karma'))->toBeFalse()
        ->and(dbStrings("select queue from jobs where payload like '%SendPushDelivery%'"))->toBe(['notifications']);
});

it('sends no push to a record with no login, and still writes its inbox row and email', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $to = notifyGuardian();

        app(Notifier::class)->notify('notice.alert', $to, notifyAbsence());

        expect(fakePush()->sent())->toBe([])
            ->and(NotificationDelivery::query()->where('channel', Channel::Push)->count())->toBe(0)
            ->and(InboxNotification::query()->where('recipient_id', $to->id)->count())->toBe(1);
        Mail::assertSent(NoticeMail::class, 1);
    });
});

it('emails through the email channel with the fixed subject when the type names email', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $to = notifyGuardian('pema@example.com');

        app(Notifier::class)->notify('notice.alert', $to, notifyAbsence('Absence at roll call'));

        Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('pema@example.com')
            && $mail->hasSubject('Absence at roll call')
            && $mail->text === "Karma Wangmo was absent\n\nKarma Wangmo was marked absent at roll call today.");

        $email = NotificationDelivery::query()->where('channel', Channel::Email)->sole();
        expect($email->type)->toBe('notice.alert')
            ->and($email->status)->toBe(DeliveryStatus::Sent);

        // A type that does not name email sends none, and a recipient with no email gets none.
        app(Notifier::class)->notify('notice.ping', $to, notifyAbsence(null));
        app(Notifier::class)->notify('notice.alert', new Recipient('staff', Staff::factory()->create(['email' => null])->id), notifyAbsence());
        Mail::assertSent(NoticeMail::class, 1);
        expect(InboxNotification::query()->count())->toBe(3);
    });
});

it('refuses a type whose channels name sms, and an email type without a subject', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $to = new Recipient('guardian', Guardian::factory()->create(['phone' => '+97517123456'])->id, phone: '+97517123456', email: 'pema@example.com');

        expect(fn () => app(Notifier::class)->notify('notice.reminder', $to, notifyAbsence()))->toThrow(LogicException::class, 'sms')
            ->and(fn () => app(Notifier::class)->notify('notice.alert', $to, notifyAbsence(null)))->toThrow(LogicException::class, 'subject')
            // Even when this recipient has no email: the type names email, so the notice needs its subject.
            ->and(fn () => app(Notifier::class)->notify('notice.alert', new Recipient('guardian', $to->id), notifyAbsence(null)))->toThrow(LogicException::class, 'subject')
            ->and(fn () => app(Notifier::class)->notify('notice.alert', $to, notifyAbsence("Two\nlines")))->toThrow(LogicException::class, 'subject')
            // The inbox is keyed by a guardian, staff or student record.
            ->and(fn () => app(Notifier::class)->notify('notice.ping', new Recipient('school', (string) Str::uuid7()), notifyAbsence()))->toThrow(LogicException::class, 'school')
            ->and(fn () => app(Notifier::class)->notify('notice.ping', $to, new AppNotice(' ', 'Body', 'attendance.day')))->toThrow(LogicException::class);

        expect(InboxNotification::query()->count())->toBe(0)
            ->and(NotificationDelivery::query()->count())->toBe(0);
        Mail::assertNothingSent();
    });
});

it('drops a device token FCM answers UNREGISTERED and keeps one answering INVALID_ARGUMENT', function (): void {
    [$a] = twoSchools();
    useFcmTestCredentials();
    app()->instance(PushTransport::class, app(FcmTransport::class));
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if ($request->url() === 'https://oauth2.googleapis.com/token') {
            return Http::response(['access_token' => 'ya29.test-token', 'expires_in' => 3599]);
        }

        $message = $request['message'];
        $token = is_array($message) ? ($message['token'] ?? null) : null;

        return match ($token) {
            'gone-token' => Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [
                ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED'],
            ]]], 404),
            'bad-token' => Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'details' => [
                ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'INVALID_ARGUMENT'],
            ]]], 400),
            default => Http::response(['name' => 'projects/hillview-push/messages/1']),
        };
    });

    inSchool($a, function (): void {
        $to = notifyGuardian();
        $user = bindLogin(SubjectKind::Guardian, $to->id);
        $gone = notifyDevice($user, 'gone-token');
        $bad = notifyDevice($user, 'bad-token');
        $good = notifyDevice($user, 'good-token');

        app(Notifier::class)->notify('notice.ping', $to, notifyAbsence());

        expect(DeviceToken::query()->whereKey([$gone->id, $bad->id, $good->id])->pluck('id')->all())->toEqualCanonicalizing([$bad->id, $good->id]);

        $outcome = fn (DeviceToken $device): array => (function (NotificationDelivery $d): array {
            return [$d->status, $d->error, $d->sent_at !== null];
        })(NotificationDelivery::query()->where('channel', Channel::Push)->where('to_value', $device->id)->sole());
        expect($outcome($gone))->toBe([DeliveryStatus::Failed, 'token_gone', false])
            ->and($outcome($bad))->toBe([DeliveryStatus::Failed, 'failed', false])
            ->and($outcome($good))->toBe([DeliveryStatus::Sent, null, true]);
    });
});

it('keeps inbox rows of two schools apart', function (): void {
    [$a, $b] = twoSchools();

    $toA = inSchool($a, fn (): Recipient => notifyGuardian());
    $toB = inSchool($b, fn (): Recipient => notifyGuardian());
    inSchool($a, fn () => app(Notifier::class)->notify('notice.ping', $toA, notifyAbsence()));
    inSchool($b, fn () => app(Notifier::class)->notify('notice.ping', $toB, notifyAbsence()));
    inSchool($b, fn () => app(Notifier::class)->notify('notice.ping', $toB, notifyAbsence()));

    expect(inSchool($a, fn (): array => InboxNotification::query()->pluck('recipient_id')->all()))->toBe([$toA->id])
        ->and(inSchool($b, fn (): array => InboxNotification::query()->pluck('recipient_id')->unique()->values()->all()))->toBe([$toB->id])
        ->and(inSchool($a, fn (): int => InboxNotification::query()->where('recipient_id', $toB->id)->count()))->toBe(0);
});

it('prunes inbox rows older than 90 days only', function (): void {
    [$a, $b] = twoSchools();

    $old = fn (School $school, int $days): InboxNotification => inSchool($school, fn (): InboxNotification => InboxNotification::factory()->create(['created_at' => now()->subDays($days)]));
    $stale = $old($a, 91);
    $kept = $old($a, 89);
    $otherSchool = $old($b, 120);

    inSchool($a, fn () => PruneInbox::dispatch());

    expect(inSchool($a, fn (): array => InboxNotification::query()->pluck('id')->all()))->toBe([$kept->id])
        ->and(inSchool($b, fn (): array => InboxNotification::query()->pluck('id')->all()))->toBe([$otherSchool->id])
        ->and($stale->id)->not->toBe($kept->id);

    // Scheduled daily: one job per active school.
    Queue::fake();
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === PruneInbox::SCHEDULE);
    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('0 0 * * *');
    $event?->run(app());
    $schools = Queue::pushed(PruneInbox::class)->map(fn (mixed $job): string => $job instanceof PruneInbox ? $job->schoolId : '')->all();
    expect($schools)->toContain($a->id, $b->id);
});
