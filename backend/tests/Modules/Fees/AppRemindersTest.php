<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\RejectPaymentClaim;
use App\Modules\Fees\Actions\SaveReminderSettings;
use App\Modules\Fees\Actions\SendFeeReminders;
use App\Modules\Fees\Livewire\Reminders;
use App\Modules\Fees\Livewire\RemindersLog;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\Fees\Support\ReminderRecipient;
use App\Modules\Fees\Support\ReminderText;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\School\Models\Section;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * Overdue reminders by the app (F7; P24, P25, P26): with `fees.reminders.channel` at `app`, the default, each student
 * owed a step is told through the inbox, push and email (`fees.overdue_reminder_app`), to the guardian the SMS would
 * go to but whether or not they have a phone, with no SMS gateway needed. `sms` keeps the old path, metered and
 * capped.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    fakeSmsInstall();
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeePayments::school() (fees from March 2026, Nu. 14,000 a month, the accountant signed in) with Pema Dorji's March
 * tuition charged (due 10 March 2026), and a cap of 100 SMS a month, reminders switched on (unless $on is false). No
 * guardian yet.
 *
 * @return array{school: School, section: Section, pema: Enrolment}
 */
function appRmSchool(bool $on = true): array
{
    ['school' => $school, 'section' => $section, 'pema' => $pema] = FeePayments::school();
    $school->forceFill(['sms_monthly_cap' => 100])->save();
    // Reminders start off (owner decision D2): accounts switched them on, unless $on is false.
    if ($on) {
        SchoolSetting::factory()->create(['key' => 'fees.reminders.enabled', 'value' => true]);
    }

    return ['school' => $school, 'section' => $section, 'pema' => $pema];
}

/** A guardian of $enrolment's student in $role's slot, with $phone, $email and, with $app, a login on one phone. */
function appRmGuardian(Enrolment $enrolment, string $name, ?GuardianRole $role = GuardianRole::Mother, bool $primary = true, ?string $phone = null, ?string $email = null, bool $app = false): Guardian
{
    $guardian = Guardian::factory()->create(['name' => $name, 'phone' => $phone, 'email' => $email]);
    GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $enrolment->student_id, 'role' => $role, 'is_primary' => $primary]);
    if ($app) {
        DeviceToken::factory()->create(['user_id' => bindLogin(SubjectKind::Guardian, $guardian->id)->id, 'token' => 'phone-of-'.$guardian->id]);
    }

    return $guardian;
}

/**
 * SendFeeReminders on $day at 10:30 in Thimphu, as the job runs it.
 *
 * @return array<string, mixed>
 */
function appRmRun(string $day): array
{
    Carbon::setTestNow(CarbonImmutable::parse("{$day} 10:30", 'Asia/Thimphu')->utc());
    app()->forgetInstance(SmsUsage::class);

    return app(SendFeeReminders::class)->handle(app(SchoolClock::class)->today());
}

/** @return list<array{string, string, int, string}> every reminder as [day, first name, step, outcome] */
function appRmRows(): array
{
    return array_values(FeeReminder::query()->with('student')->orderBy('reminder_date')->orderBy('id')->get()
        ->map(fn (FeeReminder $row): array => [$row->reminder_date->toDateString(), $row->student->first_name, $row->step, $row->outcome->value])->all());
}

/**
 * The guardians ReminderRecipient::everyone() gives, as their ids.
 *
 * @param  array<string, non-empty-list<Guardian>>  $guardians
 * @return array<string, list<string>>
 */
function appRmIds(array $guardians): array
{
    return array_map(fn (array $theirs): array => array_map(fn (Guardian $g): string => $g->id, $theirs), $guardians);
}

/** The SMS text field's hint, which shows only with the field. */
function appRmTemplateHint(): string
{
    return __('fees.reminders.template_hint', ['placeholders' => implode(', ', ReminderText::PLACEHOLDERS)]);
}

/** The school's reminder settings saved by the accountant: on, $days, repeat 30, at 10:00, the default text, by $channel. */
function appRmSettings(string $days, string $channel = 'app'): void
{
    app(SaveReminderSettings::class)->handle(true, $days, 30, '10:00', ReminderText::DEFAULT, $channel);
}

it('starts every school with reminders off until accounts switch them on (owner decision D2)', function (): void {
    ['pema' => $pema] = appRmSchool(on: false);
    appRmGuardian($pema, 'Deki Dorji', email: 'deki@example.com', app: true);

    // Pema is overdue, yet nobody is told: the setting's default is off.
    expect(app(Settings::class)->bool('fees.reminders.enabled'))->toBeFalse()
        ->and(appRmRun('2026-03-13'))->toMatchArray(['enabled' => false, 'notified' => 0])
        ->and(appRmRows())->toBe([])
        ->and(InboxNotification::query()->count())->toBe(0);
    Livewire::test(Reminders::class)->assertSet('enabled', false);

    // Accounts switch them on: the next run reminds her.
    appRmSettings('3, 10, 20');
    expect(appRmRun('2026-03-14'))->toMatchArray(['enabled' => true, 'notified' => 1]);
});

it('sends an overdue reminder to every current guardian in the inbox, by push and by email, with no SMS gateway (owner decision D3)', function (): void {
    ['pema' => $pema] = appRmSchool();
    $deki = appRmGuardian($pema, 'Deki Dorji', email: 'deki@example.com', app: true);
    // Not the primary, but a current guardian too: told as well (owner decision D3).
    $tashi = appRmGuardian($pema, 'Tashi Dorji', GuardianRole::Father, primary: false, phone: '+97517000002', email: 'tashi@example.com', app: true);
    // The production binding: the log driver is the only SMS sender there is, and production refuses it.
    app()->forgetInstance(SmsSender::class);
    config(['sms.driver' => 'log']);
    app()->detectEnvironment(fn (): string => 'production');

    $counts = appRmRun('2026-03-13');

    // One reminder for the child (its step and gap are the child's), told to both.
    expect($counts)->toMatchArray(['enabled' => true, 'no_gateway' => false, 'in_arrears' => 1, 'due' => 1, 'notified' => 1, 'skipped_no_parent' => 0, 'sent' => 0, 'failed' => 0]);

    $body = 'Fees of Nu. 14,000.00 for Pema are overdue since 10 Mar. Pay in mBoB or MPay, then send the proof in the app.';
    expect(InboxNotification::query()->orderBy('id')->get()->map(fn (InboxNotification $n): array => [$n->type, $n->recipient_id, $n->title, $n->body, $n->target_kind, $n->target_id, $n->student_id])->all())
        ->toBe([
            ['fees.overdue_reminder_app', $deki->id, 'Fees overdue for Pema', $body, 'fees.child', $pema->student_id, $pema->student_id],
            ['fees.overdue_reminder_app', $tashi->id, 'Fees overdue for Pema', $body, 'fees.child', $pema->student_id, $pema->student_id],
        ])
        ->and(NotificationDelivery::query()->orderBy('channel')->orderBy('recipient_id')->get()->map(fn (NotificationDelivery $d): array => [$d->type, $d->channel, $d->recipient_id])->all())
        ->toEqualCanonicalizing([['fees.overdue_reminder_app', Channel::Email, $deki->id], ['fees.overdue_reminder_app', Channel::Push, $deki->id], ['fees.overdue_reminder_app', Channel::Email, $tashi->id], ['fees.overdue_reminder_app', Channel::Push, $tashi->id]])
        ->and(fakePush()->sent())->toHaveCount(2)
        ->and(fakePush()->sent()[0]['message']->recordId)->toBe($pema->student_id);
    Mail::assertSent(NoticeMail::class, 2);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('deki@example.com') && $mail->noticeSubject === 'Fees overdue'
        && $mail->text === "Fees overdue for Pema\n\n{$body}");
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('tashi@example.com'));

    // The row names the first of them by the SMS's order: the primary.
    $row = FeeReminder::query()->sole();
    expect($row->outcome)->toBe(ReminderOutcome::Notified)
        ->and($row->guardian_id)->toBe($deki->id)
        ->and($row->delivery_id)->toBeNull()
        ->and($row->step)->toBe(1);
});

it('tells each current guardian once for each child, names the first by slot, and counts the child told unless every notice failed (owner decision D3)', function (): void {
    ['section' => $section, 'pema' => $pema] = appRmSchool();
    // Pema: no primary; her mother linked first, her father second (the father comes first by slot); an uncle taken off.
    $deki = appRmGuardian($pema, 'Deki Dorji', GuardianRole::Mother, primary: false);
    $ugyen = appRmGuardian($pema, 'Ugyen Dorji', GuardianRole::Father, primary: false);
    $gone = appRmGuardian($pema, 'Kinley Wangdi', GuardianRole::Guardian, primary: false);
    GuardianStudent::query()->where('guardian_id', $gone->id)->firstOrFail()
        ->forceFill(['ended_at' => now(), 'ended_by_user_id' => auth()->id(), 'end_reason' => 'Moved away'])->save();
    // Karma: his father linked first, then Deki, his mother too, marked primary (so first, whatever the slots); his
    // father's notices fail.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    $sangay = appRmGuardian($karma, 'Sangay Dorji', GuardianRole::Father, primary: false);
    GuardianStudent::factory()->create(['guardian_id' => $deki->id, 'student_id' => $karma->student_id, 'role' => GuardianRole::Mother, 'is_primary' => true]);
    // Sonam: his only guardian's notice fails.
    $sonam = FeeEnrolments::enrol($section, 'Sonam');
    FeeDues::generate($sonam, '2026-03-01');
    $pem = appRmGuardian($sonam, 'Pem Choden');
    InboxNotification::creating(function (InboxNotification $row) use ($sangay, $pem): void {
        if (in_array($row->recipient_id, [$sangay->id, $pem->id], true)) {
            throw new RuntimeException('The inbox refused it.');
        }
    });

    expect(appRmIds(ReminderRecipient::everyone([$pema->student_id, $karma->student_id, (string) Str::uuid7()])))
        ->toEqualCanonicalizing([$pema->student_id => [$ugyen->id, $deki->id], $karma->student_id => [$deki->id, $sangay->id]])
        ->and(appRmIds(ReminderRecipient::everyone([$karma->student_id])))->toBe([$karma->student_id => [$deki->id, $sangay->id]]);
    // The preview names them all, in that order.
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-13 10:30', 'Asia/Thimphu')->utc());
    Livewire::test(Reminders::class)->assertSeeText('Ugyen Dorji, Deki Dorji')->assertSeeText('Deki Dorji, Sangay Dorji');

    Exceptions::fake();
    $counts = appRmRun('2026-03-13');

    // Each failed notice is reported, by the student only: Sangay's and Pem's.
    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(fn (ScrubbedFailure $e): bool => str_contains($e->getMessage(), "Fee reminder notice for student [{$karma->student_id}]"));
    expect($counts)->toMatchArray(['due' => 3, 'notified' => 2, 'failed' => 1])
        ->and(FeeReminder::query()->get()->map(fn (FeeReminder $r): array => [$r->student_id, $r->outcome, $r->guardian_id])->all())
        ->toEqualCanonicalizing([
            [$pema->student_id, ReminderOutcome::Notified, $ugyen->id],
            [$karma->student_id, ReminderOutcome::Notified, $deki->id],
            [$sonam->student_id, ReminderOutcome::Failed, $pem->id],
        ])
        // Deki is told once for each of her two children; Ugyen once; nobody taken off.
        ->and(InboxNotification::query()->get()->map(fn (InboxNotification $n): array => [$n->recipient_id, $n->student_id])->all())
        ->toEqualCanonicalizing([[$ugyen->id, $pema->student_id], [$deki->id, $pema->student_id], [$deki->id, $karma->student_id]]);
});

it('records notified, takes the step and keeps the minimum gap after it', function (): void {
    ['pema' => $pema] = appRmSchool();
    appRmGuardian($pema, 'Deki Dorji');
    appRmSettings('3, 5');

    appRmRun('2026-03-13');
    // Step 2 falls on 15 March, within seven days of the reminder of the 13th: it waits.
    expect(appRmRun('2026-03-15')['due'])->toBe(0);
    appRmRun('2026-03-20');
    // Step 2 is taken: nothing more until the repeat, 30 days after it (14 April).
    expect(appRmRun('2026-03-27')['due'])->toBe(0)
        ->and(appRmRun('2026-04-13')['due'])->toBe(0);
    appRmRun('2026-04-14');

    expect(appRmRows())->toBe([
        ['2026-03-13', 'Pema', 1, 'notified'],
        ['2026-03-20', 'Pema', 2, 'notified'],
        ['2026-04-14', 'Pema', 3, 'notified'],
    ])
        ->and(InboxNotification::query()->count())->toBe(3)
        ->and(fakeSms()->sent)->toBe([]);
});

it('reminds a guardian with no phone, and records skipped_no_parent for a child with no current guardian', function (): void {
    ['section' => $section, 'pema' => $pema] = appRmSchool();
    // Pema's only guardian has no phone and no email: the inbox still reaches her.
    $deki = appRmGuardian($pema, 'Deki Dorji');
    // Karma has nobody; Sonam's father was taken off him.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    $sonam = FeeEnrolments::enrol($section, 'Sonam');
    FeeDues::generate($sonam, '2026-03-01');
    $gone = appRmGuardian($sonam, 'Ugyen Dorji', GuardianRole::Father, phone: '+97517000003', email: 'ugyen@example.com');
    GuardianStudent::query()->where('guardian_id', $gone->id)->firstOrFail()
        ->forceFill(['ended_at' => now(), 'ended_by_user_id' => auth()->id(), 'end_reason' => 'Moved away'])->save();
    // The pick, phone or not (P25); with the phone asked for, as the SMS and the defaulters report ask, none.
    expect(array_map(fn (Guardian $g): string => $g->id, ReminderRecipient::forStudents([$pema->student_id, $karma->student_id, $sonam->student_id], needsPhone: false)))
        ->toBe([$pema->student_id => $deki->id])
        ->and(ReminderRecipient::forStudents([$pema->student_id]))->toBe([]);

    $counts = appRmRun('2026-03-13');

    expect($counts)->toMatchArray(['due' => 3, 'notified' => 1, 'skipped_no_parent' => 2, 'skipped_no_phone' => 0])
        ->and(FeeReminder::query()->orderBy('outcome')->get()->map(fn (FeeReminder $r): array => [$r->student_id, $r->outcome, $r->guardian_id])->all())
        ->toEqualCanonicalizing([
            [$pema->student_id, ReminderOutcome::Notified, $deki->id],
            [$karma->student_id, ReminderOutcome::SkippedNoParent, null],
            [$sonam->student_id, ReminderOutcome::SkippedNoParent, null],
        ])
        ->and(InboxNotification::query()->pluck('recipient_id')->all())->toBe([$deki->id])
        ->and(NotificationDelivery::query()->count())->toBe(0);
    Mail::assertNothingSent();

    // The step is taken: a guardian linked to Karma the next day is not told until the next step.
    appRmGuardian($karma, 'Pem Zangmo');
    expect(appRmRun('2026-03-14')['due'])->toBe(0);
});

it('writes only an inbox row for a guardian with no email and no login', function (): void {
    ['pema' => $pema] = appRmSchool();
    $deki = appRmGuardian($pema, 'Deki Dorji', phone: '+97517000001');

    $counts = appRmRun('2026-03-13');

    // Review Focus 5: no error, the inbox row alone (seen when she signs in later), the reminder notified.
    expect($counts)->toMatchArray(['notified' => 1, 'failed' => 0])
        ->and(InboxNotification::query()->sole()->recipient_id)->toBe($deki->id)
        ->and(NotificationDelivery::query()->count())->toBe(0)
        ->and(fakePush()->sent())->toBe([])
        ->and(fakeSms()->sent)->toBe([])
        ->and(FeeReminder::query()->sole()->outcome)->toBe(ReminderOutcome::Notified);
    Mail::assertNothingSent();
});

it('sends nothing twice on a second run the same day', function (): void {
    ['pema' => $pema] = appRmSchool();
    appRmGuardian($pema, 'Deki Dorji', email: 'deki@example.com', app: true);

    expect(appRmRun('2026-03-13')['notified'])->toBe(1);
    $again = appRmRun('2026-03-13');

    expect($again)->toMatchArray(['due' => 0, 'notified' => 0])
        ->and(InboxNotification::query()->count())->toBe(1)
        ->and(fakePush()->sent())->toHaveCount(1)
        ->and(FeeReminder::query()->count())->toBe(1);
    Mail::assertSent(NoticeMail::class, 1);
});

it('still sends by SMS, metered and capped, when the school chooses SMS', function (): void {
    ['school' => $school, 'section' => $section, 'pema' => $pema] = appRmSchool();
    $school->forceFill(['sms_monthly_cap' => 1])->save();
    appRmGuardian($pema, 'Deki Dorji', phone: '+97517000001', email: 'deki@example.com', app: true);
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    appRmGuardian($karma, 'Pem Zangmo', phone: '+97517000002');

    // By the app, the SMS cap does not count: both are told.
    $byApp = appRmRun('2026-03-13');
    expect($byApp)->toMatchArray(['notified' => 2, 'sent' => 0, 'skipped_cap' => 0, 'stopped_at_cap' => false])
        ->and(fakeSms()->sent)->toBe([]);

    // By SMS, the next step: one SMS, metered, then the cap stops the run.
    appRmSettings('3, 10', 'sms');
    $bySms = appRmRun('2026-03-20');

    expect($bySms)->toMatchArray(['sent' => 1, 'skipped_cap' => 1, 'notified' => 0, 'stopped_at_cap' => true])
        ->and(fakeSms()->sent)->toHaveCount(1)
        ->and(fakeSms()->sent[0]['message'])->toStartWith('Dear parent, fees of Nu. 14,000 for')
        ->and(app(SmsUsage::class)->sentThisMonth())->toBe(1)
        ->and(InboxNotification::query()->count())->toBe(2)
        ->and(array_slice(appRmRows(), 2))->toEqualCanonicalizing([['2026-03-20', 'Pema', 2, 'sent'], ['2026-03-20', 'Karma', 2, 'skipped_cap']]);
});

it('puts no name or amount in the push or the email subject', function (): void {
    ['pema' => $pema] = appRmSchool();
    appRmGuardian($pema, 'Deki Dorji', email: 'deki@example.com', app: true);

    appRmRun('2026-03-13');

    $sent = fakePush()->sent();
    expect($sent)->toHaveCount(1);
    $message = $sent[0]['message'];
    expect(array_keys($message->data()))->toBe(['type', 'school_id', 'record_id'])
        ->and($message->data()['type'])->toBe('fees.overdue_reminder_app');
    $payload = (string) json_encode([$message->data(), $message->notification()]);
    $subjects = [];
    Mail::assertSent(NoticeMail::class, function (NoticeMail $mail) use (&$subjects): bool {
        $subjects[] = $mail->noticeSubject;

        return true;
    });
    expect($subjects)->toBe(['Fees overdue']);
    foreach (['Pema', 'Dorji', '14,000', '14000'] as $private) {
        expect(str_contains($payload, $private))->toBeFalse("push: {$private}")
            ->and(str_contains($subjects[0], $private))->toBeFalse("subject: {$private}");
    }
});

it('shows the channel choice and hides the SMS cap for app reminders', function (): void {
    ['pema' => $pema] = appRmSchool();
    appRmGuardian($pema, 'Deki Dorji');
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-13 10:30', 'Asia/Thimphu')->utc());

    $page = Livewire::test(Reminders::class)->assertOk()
        ->assertSet('channel', 'app')
        ->assertSeeText(__('fees.reminders.channel'))
        ->assertSeeText(__('fees.reminders.channel_app'))
        ->assertSeeText(__('fees.reminders.channel_sms'))
        // The SMS parts are for SMS only.
        ->assertDontSeeText(__('fees.reminders.usage_title'))
        ->assertDontSeeText(appRmTemplateHint())
        ->assertDontSeeText(trans_choice('fees.reminders.segments', 1, ['count' => 1]))
        // The preview: the guardian with no phone, and the app's text.
        ->assertSeeText('Deki Dorji')
        ->assertSeeText('Fees of Nu. 14,000.00 for Pema are overdue since 10 Mar.');

    $page->set('channel', 'sms')
        ->assertSeeText(__('fees.reminders.usage_title'))
        ->assertSeeText(appRmTemplateHint())
        // By SMS, Deki has no phone: nobody gets it.
        ->assertSeeText(__('fees.reminders.no_phone'))
        ->call('save')->assertHasNoErrors();
    expect(app(Settings::class)->string('fees.reminders.channel'))->toBe('sms');

    $page->set('channel', 'fax')->call('save')->assertHasErrors('channel');
    expect(app(Settings::class)->string('fees.reminders.channel'))->toBe('sms');
});

it('labels the new outcomes in the log, and keeps their guardian rule in the database', function (): void {
    ['pema' => $pema] = appRmSchool();
    $deki = appRmGuardian($pema, 'Deki Dorji');
    FeeReminder::factory()->create(['student_id' => $pema->student_id, 'guardian_id' => $deki->id, 'outcome' => ReminderOutcome::Notified, 'reminder_date' => '2026-03-13']);
    FeeReminder::factory()->create(['outcome' => ReminderOutcome::SkippedNoParent, 'reminder_date' => '2026-03-14']);

    Livewire::test(RemindersLog::class)->assertOk()
        ->assertSeeText(__('fees.reminders.outcome.notified'))
        ->assertSeeText(__('fees.reminders.outcome.skipped_no_parent'))
        ->assertSeeText('Deki Dorji');

    expect(ReminderOutcome::taking())->toBe([ReminderOutcome::Sent, ReminderOutcome::SkippedNoPhone, ReminderOutcome::Notified, ReminderOutcome::SkippedNoParent]);

    // Notified names its guardian and has no delivery; no parent names none.
    $refused = function (ReminderOutcome $outcome, ?string $guardianId, ?string $deliveryId = null): bool {
        try {
            DB::transaction(fn () => FeeReminder::factory()->create(['outcome' => $outcome, 'guardian_id' => $guardianId, 'delivery_id' => $deliveryId, 'reminder_date' => '2026-03-15']));
        } catch (QueryException) {
            return true;
        }

        return false;
    };
    expect($refused(ReminderOutcome::Notified, null))->toBeTrue()
        ->and($refused(ReminderOutcome::SkippedNoParent, $deki->id))->toBeTrue()
        ->and($refused(ReminderOutcome::Notified, $deki->id, (string) Str::uuid7()))->toBeTrue()
        ->and($refused(ReminderOutcome::Notified, $deki->id))->toBeFalse();
});

it('sends no reminder while payment proof for the child waits, and reminds again once it is rejected', function (): void {
    ['pema' => $pema] = appRmSchool();
    $deki = appRmGuardian($pema, 'Deki Dorji', email: 'deki@example.com');
    appRmSettings('3, 5');
    // Deki sent proof on the 12th; it waits for accounts (review I1, P104).
    $claim = FeePaymentClaim::factory()->create(['student_id' => $pema->student_id, 'sent_by_guardian_id' => $deki->id, 'paid_on' => '2026-03-12']);
    // An earlier proof, rejected, silences nothing.
    FeePaymentClaim::factory()->rejected()->create(['student_id' => $pema->student_id, 'sent_by_guardian_id' => $deki->id, 'paid_on' => '2026-03-11']);

    expect(appRmRun('2026-03-13'))->toMatchArray(['due' => 0, 'notified' => 0])
        ->and(FeeReminder::query()->count())->toBe(0)
        ->and(InboxNotification::query()->count())->toBe(0);

    // The accountant rejects it: the next run owes the step and tells her.
    app(RejectPaymentClaim::class)->handle($claim, 'The journal number is not on the bank statement.');

    expect(appRmRun('2026-03-14'))->toMatchArray(['due' => 1, 'notified' => 1])
        ->and(appRmRows())->toBe([['2026-03-14', 'Pema', 1, 'notified']]);
});

it('picks by slot, father, mother, guardian, then none, whatever order the links were made in', function (): void {
    ['section' => $section, 'pema' => $pema] = appRmSchool();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $sonam = FeeEnrolments::enrol($section, 'Sonam');
    // No primary for any of them; each one's later link has the earlier slot.
    appRmGuardian($pema, 'Deki Dorji', GuardianRole::Mother, primary: false);
    $father = appRmGuardian($pema, 'Ugyen Dorji', GuardianRole::Father, primary: false);
    appRmGuardian($karma, 'Aum Pem', GuardianRole::Guardian, primary: false);
    $mother = appRmGuardian($karma, 'Pem Zangmo', GuardianRole::Mother, primary: false);
    appRmGuardian($sonam, 'Nobody Said', null, primary: false);
    $guardian = appRmGuardian($sonam, 'Aum Choden', GuardianRole::Guardian, primary: false);

    expect(array_map(fn (Guardian $g): string => $g->id, ReminderRecipient::forStudents([$pema->student_id, $karma->student_id, $sonam->student_id], needsPhone: false)))
        ->toEqualCanonicalizing([$pema->student_id => $father->id, $karma->student_id => $mother->id, $sonam->student_id => $guardian->id]);
});

it('tells the run\'s progress after each student, and skips one reminded today without stopping', function (): void {
    ['section' => $section, 'pema' => $pema] = appRmSchool();
    appRmGuardian($pema, 'Deki Dorji');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    appRmGuardian($karma, 'Pem Zangmo');
    appRmSettings('3');
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-13 10:30', 'Asia/Thimphu')->utc());
    $today = app(SchoolClock::class)->today();
    // The first of the two by id was reminded earlier today: the other is still owed its step.
    $first = min($pema->student_id, $karma->student_id);
    $second = max($pema->student_id, $karma->student_id);
    FeeReminder::factory()->create(['student_id' => $first, 'reminder_date' => '2026-03-13', 'oldest_due_on' => '2026-03-10', 'step' => 1]);

    $due = app(SendFeeReminders::class)->due($today);
    $seen = [];
    $counts = app(SendFeeReminders::class)->handle($today, function (array $counts) use (&$seen): void {
        $seen[] = $counts['notified'];
    });

    expect(array_map(fn ($one): string => $one->studentId, $due))->toBe([$second])
        ->and($counts)->toMatchArray(['due' => 1, 'notified' => 1])
        ->and($seen)->toBe([1]);
});
