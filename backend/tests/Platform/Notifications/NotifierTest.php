<?php

declare(strict_types=1);

use App\Modules\People\Models\Student;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Money\Money;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\Channels\SmsChannel;
use App\Platform\Notifications\Contracts\ActiveStudentCount;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Jobs\SendSmsDelivery;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Recipient;
use App\Platform\Notifications\SmsCapReached;
use App\Platform\Notifications\SmsGatewayMissing;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Owner\OwnerUsage;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enableNotifications();
    fakeSmsInstall();
});

function guardianRecipient(?string $phone = '+97517123456'): Recipient
{
    return new Recipient('guardian', (string) Str::uuid7(), $phone);
}

/** Notifier::send in $school, with a fresh SmsUsage (as a new request or job would have). */
function notify(School $school, string $text = 'Fees are due.', string $type = 'notice.reminder', ?Recipient $to = null): NotificationDelivery
{
    return inSchool($school, function () use ($text, $type, $to): NotificationDelivery {
        app()->forgetInstance(SmsUsage::class);

        return app(Notifier::class)->send($type, $to ?? guardianRecipient(), $text);
    });
}

function withCap(School $school, ?int $cap): School
{
    $school->forceFill(['sms_monthly_cap' => $cap])->save();

    return $school;
}

/**
 * The school's sms_usage_monthly rows, as [month, count (messages), segments, cost_amount].
 *
 * @return list<array<string, mixed>>
 */
function usageRows(School $school): array
{
    return inSchool($school, fn (): array => dbRows('select month::text as month, count, segments, cost_amount from sms_usage_monthly order by month'));
}

it('an SMS is logged and metered to its school', function (): void {
    [$a, $b] = twoSchools();
    withCap($a, 100);
    config(['sms.segment_cost_amount' => 25]);
    $to = guardianRecipient('+97517654321');

    $delivery = notify($a, 'Fees of Nu. 14,000.00 for Pema are overdue.', to: $to);

    expect(fakeSms()->sent)->toBe([['to' => '+97517654321', 'message' => 'Fees of Nu. 14,000.00 for Pema are overdue.']]);
    $stored = inSchool($a, fn () => NotificationDelivery::query()->findOrFail($delivery->id));
    expect($stored->school_id)->toBe($a->id)
        ->and($stored->type)->toBe('notice.reminder')
        ->and($stored->channel)->toBe(Channel::Sms)
        ->and($stored->recipient_kind)->toBe('guardian')
        ->and($stored->recipient_id)->toBe($to->id)
        ->and($stored->to_value)->toBe('+97517654321')
        ->and($stored->status)->toBe(DeliveryStatus::Sent)
        ->and($stored->segments)->toBe(1)
        ->and($stored->cost_amount)->toEqual(Money::chhetrum(25))
        ->and($stored->sent_at)->not->toBeNull();

    $month = inSchool($a, fn (): string => app(SchoolClock::class)->today()->startOfMonth()->toDateString());
    expect(usageRows($a))->toBe([['month' => $month, 'count' => 1, 'segments' => 1, 'cost_amount' => 25]])
        ->and(usageRows($b))->toBe([])
        ->and(inSchool($a, fn (): int => app(SmsUsage::class)->sentThisMonth()))->toBe(1)
        ->and(inSchool($b, fn (): int => app(SmsUsage::class)->sentThisMonth()))->toBe(0)
        ->and(inSchool($b, fn (): int => NotificationDelivery::query()->count()))->toBe(0);
});

it('counts a long text as one message against the cap, and meters its segments for cost', function (): void {
    [$a] = twoSchools();
    withCap($a, 100);
    config(['sms.segment_cost_amount' => 25]);

    notify($a, str_repeat('a', 161));
    // Outside the GSM alphabet a segment holds 70 characters, 67 once split.
    notify($a, str_repeat('ཀ', 71));

    $month = inSchool($a, fn (): string => app(SchoolClock::class)->today()->startOfMonth()->toDateString());
    expect(inSchool($a, fn (): array => NotificationDelivery::query()->orderBy('created_at')->pluck('segments')->all()))->toBe([2, 2])
        ->and(inSchool($a, fn (): int => app(SmsUsage::class)->sentThisMonth()))->toBe(2)
        ->and(usageRows($a))->toBe([['month' => $month, 'count' => 2, 'segments' => 4, 'cost_amount' => 100]]);
});

it('a two-segment SMS uses one of the cap and two segments', function (): void {
    [$a] = twoSchools();
    withCap($a, 1);

    notify($a, str_repeat('a', 200));

    expect(inSchool($a, fn (): ?array => app(SmsUsage::class)->read(app(SchoolClock::class)->now())))->toBe(['count' => 1, 'segments' => 2, 'cost' => 0])
        ->and(fn () => notify($a, 'One more.'))->toThrow(SmsCapReached::class);
});

it('a send at the cap is skipped', function (): void {
    [$a] = twoSchools();
    withCap($a, 2);

    notify($a);
    notify($a);

    $skipped = (function () use ($a): NotificationDelivery {
        try {
            notify($a, 'One too many.');
        } catch (SmsCapReached $e) {
            return $e->delivery;
        }

        throw new LogicException('The send past the cap was not refused.');
    })();

    // With no caller transaction around the send, the skipped delivery is kept; nothing more was sent or counted.
    $stored = inSchool($a, fn () => NotificationDelivery::query()->findOrFail($skipped->id));
    expect($stored->status)->toBe(DeliveryStatus::SkippedCap)
        ->and($stored->sent_at)->toBeNull()
        ->and(fakeSms()->sent)->toHaveCount(2)
        ->and(inSchool($a, fn (): int => app(SmsUsage::class)->sentThisMonth()))->toBe(2);

    // The cap counts messages: with one place left, a two-segment text is one message and goes.
    withCap($a, 3);
    notify($a, str_repeat('a', 200));
    expect(inSchool($a, fn (): int => app(SmsUsage::class)->sentThisMonth()))->toBe(3);
});

it('uses the owner\'s fixed cap when set, else three per active student', function (): void {
    [$a, $b] = twoSchools();
    inSchool($a, function (): void {
        Student::factory()->count(2)->create();
        Student::factory()->create(['status' => 'left']);
    });
    $cap = fn (School $school): int => inSchool($school, function (): int {
        app()->forgetInstance(SmsUsage::class);

        return app(SmsUsage::class)->cap();
    });

    expect($cap($a))->toBe(6)
        // No active students: no SMS until the owner sets a number.
        ->and($cap($b))->toBe(0);

    withCap($a, 40);
    withCap($b, 0);
    expect($cap($a))->toBe(40)->and($cap($b))->toBe(0);

    // The rate follows the roll: worked out at each send, never stored.
    withCap($a, null);
    inSchool($a, fn () => Student::factory()->create());
    expect($cap($a))->toBe(9);

    // A school with no active students is skipped at its first send.
    expect(fn () => notify($b))->toThrow(SmsCapReached::class);
    expect(fakeSms()->sent)->toBe([]);
});

it('counts active students exactly as owner_usage_counts does', function (): void {
    [$a, $b] = twoSchools();
    inSchool($a, function (): void {
        Student::factory()->count(3)->create();
        Student::factory()->count(2)->create(['status' => 'left']);
    });

    $usage = app(OwnerUsage::class)->all();

    expect(inSchool($a, fn (): int => app(ActiveStudentCount::class)->current()))->toBe(3)
        ->and($usage[$a->id]['students'])->toBe(3)
        ->and(inSchool($b, fn (): int => app(ActiveStudentCount::class)->current()))->toBe($usage[$b->id]['students']);
});

it('refuses an unregistered notification type', function (string $type): void {
    [$a] = twoSchools();
    withCap($a, 100);

    expect(fn () => notify($a, type: $type))->toThrow(LogicException::class);
    expect(inSchool($a, fn (): int => NotificationDelivery::query()->count()))->toBe(0)
        ->and(fakeSms()->sent)->toBe([]);
})->with(['unknown type' => 'notice.unknown', 'not a module.name key' => 'reminder']);

it('refuses a type with no channel it can use, and a recipient with no phone', function (): void {
    [$a] = twoSchools();
    withCap($a, 100);

    // send() is the SMS channel; a type that only emails goes through Notifier::email() (EmailNoticeTest).
    expect(fn () => notify($a, type: 'notice.letter'))->toThrow(LogicException::class);
    expect(fn () => notify($a, to: guardianRecipient(null)))->toThrow(LogicException::class);
    expect(inSchool($a, fn (): int => NotificationDelivery::query()->count()))->toBe(0);
});

it('refuses a notifications entry in a manifest that is not keyed by its module or names no known channel', function (array $notifications): void {
    expect(fn () => ModuleManifest::fromArray([...Fixtures::NOTICES_MANIFEST, 'notifications' => $notifications]))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'another module\'s key' => [['fees.reminder' => ['channels' => ['sms']]]],
    'unknown channel' => [['notice.ping' => ['channels' => ['fax']]]],
    'push without inbox' => [['notice.ping' => ['channels' => ['push', 'email']]]],
    'no channels' => [['notice.ping' => ['channels' => []]]],
    'not a list' => [['notice.ping' => 'sms']],
]);

it('sends after commit, and a rolled-back send leaves no delivery and no count', function (): void {
    [$a] = twoSchools();
    withCap($a, 100);

    inSchool($a, function (): void {
        DB::transaction(function (): void {
            app(Notifier::class)->send('notice.reminder', guardianRecipient(), 'Committed.');
            expect(fakeSms()->sent)->toBe([]);
        });
    });
    expect(fakeSms()->sent)->toHaveCount(1);

    inSchool($a, function (): void {
        try {
            DB::transaction(function (): void {
                app(Notifier::class)->send('notice.reminder', guardianRecipient(), 'Rolled back.');

                throw new RuntimeException('The caller failed.');
            });
        } catch (RuntimeException) {
        }
    });

    expect(fakeSms()->sent)->toHaveCount(1)
        ->and(inSchool($a, fn (): int => NotificationDelivery::query()->count()))->toBe(1)
        ->and(inSchool($a, fn (): int => app(SmsUsage::class)->sentThisMonth()))->toBe(1);
});

it('keeps the text out of the database, and sends it through the queue and a worker', function (): void {
    [$a] = twoSchools();
    withCap($a, 100);
    config(['queue.default' => 'database']);

    $delivery = notify($a, 'Fees for Karma are overdue.');

    expect(dbStrings('select queue from jobs'))->toBe(['notifications'])
        ->and(str_contains(dbStrings('select payload from jobs')[0], 'Karma'))->toBeFalse()
        ->and(inSchool($a, fn () => NotificationDelivery::query()->findOrFail($delivery->id)->status))->toBe(DeliveryStatus::Queued);

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true, '--tries' => 1]);

    expect(fakeSms()->sent)->toHaveCount(1)
        ->and(inSchool($a, fn () => NotificationDelivery::query()->findOrFail($delivery->id)->status))->toBe(DeliveryStatus::Sent)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('records a failed send, still counted, and never sends a delivery twice', function (): void {
    [$a] = twoSchools();
    withCap($a, 100);
    app()->instance(SmsSender::class, new class implements SmsSender
    {
        public function send(string $e164, string $message): void
        {
            throw new RuntimeException('Gateway down.');
        }
    });

    $delivery = notify($a);

    $stored = inSchool($a, fn () => NotificationDelivery::query()->findOrFail($delivery->id));
    expect($stored->status)->toBe(DeliveryStatus::Failed)
        ->and($stored->error)->toBe(RuntimeException::class)
        ->and($stored->sent_at)->toBeNull()
        // The attempt was metered when it was queued; a gateway that failed may still have charged.
        ->and(inSchool($a, fn (): int => app(SmsUsage::class)->sentThisMonth()))->toBe(1);

    // Run again (a retry, a second worker): a delivery that is no longer queued is not sent again.
    fakeSmsInstall();
    inSchool($a, fn () => (new SendSmsDelivery($delivery->id, 'Again.'))->handle(app(SmsChannel::class)));
    expect(fakeSms()->sent)->toBe([]);
});

it('reports a failed send by its class and delivery only, never the gateway\'s message', function (): void {
    [$a] = twoSchools();
    withCap($a, 100);
    // A gateway whose error repeats the number and the text, as some do.
    app()->instance(SmsSender::class, new class implements SmsSender
    {
        public function send(string $e164, string $message): void
        {
            throw new RuntimeException("Refused {$e164}: {$message}");
        }
    });
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $exception = $event->context['exception'] ?? null;
        $logged[] = $event->message.' '.($exception instanceof Throwable ? (string) $exception : '');
    });

    $delivery = notify($a, 'Fees for Sonam are overdue.', to: guardianRecipient('+97517555666'));

    expect($logged)->toHaveCount(1)
        ->and($logged[0])->toContain($delivery->id)->toContain(RuntimeException::class)
        ->and($logged[0])->not->toContain('17555666')
        ->and($logged[0])->not->toContain('Sonam');
});

it('marks a delivery still queued failed (unknown) when its job dies, and leaves a finished one alone', function (): void {
    [$a] = twoSchools();
    [$queued, $sent, $queuedJob, $sentJob] = inSchool($a, function (): array {
        $queued = NotificationDelivery::factory()->create(['status' => DeliveryStatus::Queued]);
        $sent = NotificationDelivery::factory()->create(['status' => DeliveryStatus::Sent, 'sent_at' => now()]);

        return [$queued, $sent, new SendSmsDelivery($queued->id, 'Fees are due.'), new SendSmsDelivery($sent->id, 'Fees are due.')];
    });

    // The worker calls failed() outside the job's middleware: no school is current.
    $queuedJob->failed(new RuntimeException('Worker killed.'));
    $sentJob->failed(null);

    $stored = inSchool($a, fn () => NotificationDelivery::query()->findOrFail($queued->id));
    expect($stored->status)->toBe(DeliveryStatus::Failed)
        ->and($stored->error)->toBe('unknown')
        ->and(inSchool($a, fn () => NotificationDelivery::query()->findOrFail($sent->id)->status))->toBe(DeliveryStatus::Sent);
});

it('builds without a gateway, and refuses an SMS before writing or metering anything (phase C review I5)', function (): void {
    [$a] = twoSchools();
    withCap($a, 100);
    // The production binding with no gateway driver: the log driver is refused there.
    app()->forgetInstance(SmsSender::class);
    config(['sms.driver' => 'log']);
    app()->detectEnvironment(fn (): string => 'production');

    expect(app(Notifier::class)->smsReady())->toBeFalse()
        ->and(app(SmsChannel::class)->segments('Fees are due.'))->toBe(1)
        ->and(fn () => notify($a))->toThrow(SmsGatewayMissing::class)
        ->and(inSchool($a, fn (): int => NotificationDelivery::query()->count()))->toBe(0)
        ->and(usageRows($a))->toBe([]);

    app()->detectEnvironment(fn (): string => 'testing');
    expect(app(Notifier::class)->smsReady())->toBeTrue();
});
