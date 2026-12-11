<?php

declare(strict_types=1);

use App\Platform\Money\Money;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\Channels\EmailChannel;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Jobs\SendEmailDelivery;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Recipient;
use App\Platform\Tenancy\Models\School;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enableNotifications();
});

function officeRecipient(?string $email = 'office@hillview.test'): Recipient
{
    return new Recipient('school', (string) Str::uuid7(), email: $email);
}

/** Notifier::email in $school. */
function emailNotice(School $school, string $text = 'A new message came in.', string $type = 'notice.letter', string $subject = 'New message from the website', ?Recipient $to = null): NotificationDelivery
{
    return inSchool($school, fn (): NotificationDelivery => app(Notifier::class)->email($type, $to ?? officeRecipient(), $subject, $text));
}

/**
 * The messages the array mailer (the test default) holds, as Symfony emails.
 *
 * @return list<Email>
 */
function mailedEmails(): array
{
    $transport = Mail::mailer()->getSymfonyTransport();
    if (! $transport instanceof ArrayTransport) {
        throw new LogicException('The tests send through the array mailer.');
    }

    $emails = [];
    foreach ($transport->messages() as $sent) {
        $message = $sent instanceof SentMessage ? $sent->getOriginalMessage() : null;
        if ($message instanceof Email) {
            $emails[] = $message;
        }
    }

    return $emails;
}

it('queues an email notice after the caller commits, and sends nothing when it rolls back', function (): void {
    [$a] = twoSchools();
    Mail::fake();

    inSchool($a, function (): void {
        DB::transaction(function (): void {
            app(Notifier::class)->email('notice.letter', officeRecipient(), 'New message from the website', 'Committed.');
            Mail::assertNothingSent();
        });
    });
    Mail::assertSent(NoticeMail::class, 1);

    inSchool($a, function (): void {
        try {
            DB::transaction(function (): void {
                app(Notifier::class)->email('notice.letter', officeRecipient(), 'New message from the website', 'Rolled back.');

                throw new RuntimeException('The caller failed.');
            });
        } catch (RuntimeException) {
        }
    });

    Mail::assertSent(NoticeMail::class, 1);
    expect(inSchool($a, fn (): int => NotificationDelivery::query()->count()))->toBe(1);

    // Queued on the notifications queue, encrypted: the payload holds neither the subject nor the text.
    config(['queue.default' => 'database']);
    $delivery = emailNotice($a, 'Karma asked about the bus.', subject: 'New message from the website');

    $payload = dbStrings('select payload from jobs')[0];
    expect(dbStrings('select queue from jobs'))->toBe(['notifications'])
        ->and(str_contains($payload, 'Karma'))->toBeFalse()
        ->and(str_contains($payload, 'New message'))->toBeFalse()
        ->and(inSchool($a, fn () => NotificationDelivery::query()->findOrFail($delivery->id)->status))->toBe(DeliveryStatus::Queued);
});

it('writes one delivery row on the email channel and marks it sent', function (): void {
    [$a, $b] = twoSchools();
    // Email is not metered and never capped: a school whose SMS cap is 0 still emails.
    $a->forceFill(['sms_monthly_cap' => 0])->save();
    Mail::fake();
    $to = officeRecipient('office@hillview.test');
    $text = "Sonam & Karma asked: is <grade 4> open? It's \"urgent\".";

    $delivery = emailNotice($a, $text, to: $to);

    Mail::assertSent(NoticeMail::class, 1);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('office@hillview.test')
        && $mail->hasSubject('New message from the website')
        && $mail->text === $text);
    Mail::assertNotQueued(NoticeMail::class);

    $stored = inSchool($a, fn () => NotificationDelivery::query()->findOrFail($delivery->id));
    expect($stored->school_id)->toBe($a->id)
        ->and($stored->type)->toBe('notice.letter')
        ->and($stored->channel)->toBe(Channel::Email)
        ->and($stored->recipient_kind)->toBe('school')
        ->and($stored->recipient_id)->toBe($to->id)
        ->and($stored->to_value)->toBe('office@hillview.test')
        ->and($stored->status)->toBe(DeliveryStatus::Sent)
        ->and($stored->segments)->toBe(1)
        ->and($stored->cost_amount)->toEqual(Money::zero())
        ->and($stored->error)->toBeNull()
        ->and($stored->sent_at)->not->toBeNull()
        ->and(inSchool($a, fn (): int => NotificationDelivery::query()->count()))->toBe(1)
        ->and(inSchool($b, fn (): int => NotificationDelivery::query()->count()))->toBe(0)
        ->and(inSchool($a, fn (): array => dbRows('select * from sms_usage_monthly')))->toBe([]);

    // Run again (a retry, a second worker): a delivery that is no longer queued is not sent again.
    inSchool($a, fn () => (new SendEmailDelivery($delivery->id, 'Again', 'Again.'))->handle(app(EmailChannel::class)));
    Mail::assertSent(NoticeMail::class, 1);
});

it('marks the delivery failed when the mailer throws', function (): void {
    [$a] = twoSchools();
    // A transport whose error repeats the address and the text, as some do.
    Mail::extend('broken', fn (): AbstractTransport => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Refused: '.$message->toString());
        }

        public function __toString(): string
        {
            return 'broken://';
        }
    });
    config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $exception = $event->context['exception'] ?? null;
        $logged[] = $event->message.' '.($exception instanceof Throwable ? (string) $exception : '');
    });

    $delivery = emailNotice($a, 'Pema asked about the admissions.', to: officeRecipient('office@riverside.test'));

    $stored = inSchool($a, fn () => NotificationDelivery::query()->findOrFail($delivery->id));
    expect($stored->status)->toBe(DeliveryStatus::Failed)
        ->and($stored->error)->toBe(TransportException::class)
        ->and($stored->sent_at)->toBeNull();

    // Reported by the delivery and the error's class only, never the mailer's message.
    expect($logged)->toHaveCount(1)
        ->and($logged[0])->toContain($delivery->id)->toContain(TransportException::class)
        ->and($logged[0])->not->toContain('riverside')
        ->and($logged[0])->not->toContain('Pema');

    // A job that dies before an outcome leaves a queued delivery failed `unknown`; a finished one is left alone.
    [$queued, $queuedJob, $failedJob] = inSchool($a, function () use ($delivery): array {
        $queued = NotificationDelivery::factory()->create(['channel' => Channel::Email, 'to_value' => 'office@hillview.test', 'status' => DeliveryStatus::Queued]);

        return [$queued, new SendEmailDelivery($queued->id, 'Subject', 'Text.'), new SendEmailDelivery($delivery->id, 'Subject', 'Text.')];
    });
    $queuedJob->failed(new RuntimeException('Killed.'));
    $failedJob->failed(new RuntimeException('Killed.'));

    expect(inSchool($a, fn () => NotificationDelivery::query()->findOrFail($queued->id)->error))->toBe('unknown')
        ->and(inSchool($a, fn () => NotificationDelivery::query()->findOrFail($queued->id)->status))->toBe(DeliveryStatus::Failed)
        ->and(inSchool($a, fn () => NotificationDelivery::query()->findOrFail($delivery->id)->error))->toBe(TransportException::class);
});

it('refuses a type whose channels do not include email', function (): void {
    [$a] = twoSchools();
    Mail::fake();

    expect(fn () => emailNotice($a, type: 'notice.reminder'))->toThrow(LogicException::class)
        ->and(fn () => emailNotice($a, type: 'notice.unknown'))->toThrow(LogicException::class)
        // A recipient with no email, a blank text or subject, and a subject of more than one line.
        ->and(fn () => emailNotice($a, to: new Recipient('school', (string) Str::uuid7(), '+97517123456')))->toThrow(LogicException::class)
        ->and(fn () => emailNotice($a, text: '  '))->toThrow(LogicException::class)
        ->and(fn () => emailNotice($a, subject: ' '))->toThrow(LogicException::class)
        ->and(fn () => emailNotice($a, subject: "New message\r\nBcc: someone@example.test"))->toThrow(LogicException::class)
        ->and(fn () => emailNotice($a, subject: "New message\nfrom the website"))->toThrow(LogicException::class);

    // An SMS delivery is never emailed, even when handed to the email job.
    $sms = inSchool($a, fn () => NotificationDelivery::factory()->create(['channel' => Channel::Sms, 'to_value' => '+97517123456', 'status' => DeliveryStatus::Queued]));
    inSchool($a, fn () => (new SendEmailDelivery($sms->id, 'Subject', 'Text.'))->handle(app(EmailChannel::class)));

    Mail::assertNothingSent();
    expect(inSchool($a, fn (): int => NotificationDelivery::query()->count()))->toBe(1)
        ->and(inSchool($a, fn () => NotificationDelivery::query()->findOrFail($sms->id)->status))->toBe(DeliveryStatus::Queued);
});

it('refuses a recipient email that is not normalised', function (string $email): void {
    expect(fn () => officeRecipient($email))->toThrow(InvalidArgumentException::class);
})->with([
    'uppercase' => 'Office@hillview.test',
    'padded' => ' office@hillview.test',
    'not an address' => 'office at hillview',
    'empty' => '',
]);

it('sends from the configured address with no Reply-To', function (): void {
    [$a] = twoSchools();
    config(['mail.from.address' => 'notices@school-system.test', 'mail.from.name' => 'School system']);
    $text = "Name: Sonam & Karma\nMessage: is <grade 4> open? It's \"urgent\".";

    emailNotice($a, $text, subject: 'New admission enquiry from the website', to: officeRecipient('office@hillview.test'));

    $emails = mailedEmails();
    expect($emails)->toHaveCount(1);
    $email = $emails[0];
    expect(array_map(fn (Address $address): string => $address->getAddress(), $email->getFrom()))->toBe(['notices@school-system.test'])
        ->and(array_map(fn (Address $address): string => $address->getAddress(), $email->getTo()))->toBe(['office@hillview.test'])
        ->and($email->getReplyTo())->toBe([])
        ->and($email->getCc())->toBe([])
        ->and($email->getBcc())->toBe([])
        ->and($email->getSubject())->toBe('New admission enquiry from the website')
        ->and($email->getHtmlBody())->toBeNull()
        // Plain text, as typed: nothing is HTML-escaped.
        ->and((string) $email->getTextBody())->toContain($text);
});
