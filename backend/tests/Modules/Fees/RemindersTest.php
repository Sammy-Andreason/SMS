<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\RejectRefund;
use App\Modules\Fees\Actions\ReleaseAllocation;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\SaveReminderSettings;
use App\Modules\Fees\Actions\SendFeeReminders;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\ChargeStatus;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\ChargeState;
use App\Modules\Fees\Jobs\SendFeeRemindersJob;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Queries\StudentsInArrears;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\Fees\Support\AttentionHomeCard;
use App\Modules\Fees\Support\ReminderRecipient;
use App\Modules\Fees\Support\ReminderSettings;
use App\Modules\Fees\Support\ReminderText;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Money\Money;
use App\Platform\Notifications\Channels\SmsChannel;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;
use Tests\Support\Money\ChecksBooksAfterEach;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    fakeSmsInstall();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeePayments::school() (fees from March 2026, tuition at Nu. 14,000 a month, the accountant signed in) with Pema
 * Dorji's March tuition charged (due 10 March 2026), her father as her primary guardian on +97517000001, and an SMS
 * cap of 100 a month, reminding by SMS.
 *
 * @return array{school: School, section: Section, pema: Enrolment}
 */
function rmSchool(): array
{
    ['school' => $school, 'section' => $section, 'pema' => $pema] = FeePayments::school();
    $school->forceFill(['sms_monthly_cap' => 100])->save();
    rmGuardian($pema, GuardianRole::Father, '+97517000001', primary: true);
    rmBySms();

    return ['school' => $school, 'section' => $section, 'pema' => $pema];
}

/**
 * The school sends its reminders by SMS (`fees.reminders.channel`, P24): these tests are of the SMS path. Reminders
 * start off (owner decision D2), so they are switched on too.
 */
function rmBySms(): void
{
    SchoolSetting::factory()->create(['key' => 'fees.reminders.channel', 'value' => 'sms']);
    SchoolSetting::factory()->create(['key' => 'fees.reminders.enabled', 'value' => true]);
}

/** A guardian in $role's slot of $enrolment's student, on $phone (null: none). */
function rmGuardian(Enrolment $enrolment, ?GuardianRole $role, ?string $phone, bool $primary = false): Guardian
{
    $guardian = Guardian::factory()->create(['phone' => $phone]);
    GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $enrolment->student_id, 'role' => $role, 'is_primary' => $primary]);

    return $guardian;
}

/** The school's clock set to $time on $day in Thimphu. */
function rmAt(string $day, string $time = '10:30'): void
{
    Carbon::setTestNow(CarbonImmutable::parse("{$day} {$time}", 'Asia/Thimphu')->utc());
    // A new run, as a new job would have: the cap worked out afresh.
    app()->forgetInstance(SmsUsage::class);
}

/**
 * SendFeeReminders on $day (at $time in Thimphu), as the job runs it.
 *
 * @return array<string, mixed>
 */
function rmRun(string $day, string $time = '10:30'): array
{
    rmAt($day, $time);

    return app(SendFeeReminders::class)->handle(app(SchoolClock::class)->today());
}

/** @return list<string> the texts sent so far, as "to: text" */
function rmSent(): array
{
    return array_map(fn (array $sms): string => $sms['to'].': '.$sms['message'], fakeSms()->sent);
}

/** @return list<array{string, string, int, string}> every reminder as [day, student's first name, step, outcome] */
function rmRows(): array
{
    return array_values(FeeReminder::query()->with('student')->orderBy('id')->get()
        ->map(fn (FeeReminder $row): array => [$row->reminder_date->toDateString(), $row->student->first_name, $row->step, $row->outcome->value])->all());
}

it('sends at steps 3, 10 and 20 days once each', function (): void {
    rmSchool();

    rmRun('2026-03-12');
    expect(rmSent())->toBe([]);

    $first = rmRun('2026-03-13');
    rmRun('2026-03-13', '15:00');
    rmRun('2026-03-14');
    rmRun('2026-03-19');
    rmRun('2026-03-20');
    rmRun('2026-03-29');
    rmRun('2026-03-30');
    rmRun('2026-04-28');
    rmRun('2026-04-29');

    expect(rmRows())->toBe([
        ['2026-03-13', 'Pema', 1, 'sent'],
        ['2026-03-20', 'Pema', 2, 'sent'],
        ['2026-03-30', 'Pema', 3, 'sent'],
        ['2026-04-29', 'Pema', 4, 'sent'],
    ])
        ->and(fakeSms()->sent)->toHaveCount(4)
        ->and($first)->toMatchArray(['in_arrears' => 1, 'due' => 1, 'sent' => 1, 'skipped_cap' => 0, 'stopped_at_cap' => false]);
});

it('one SMS per student to the primary guardian', function (): void {
    ['pema' => $pema, 'school' => $school, 'section' => $sectionA] = rmSchool();
    // Pema: her mother is marked primary over her father (rmSchool's), so it goes to her mother only.
    GuardianStudent::query()->where('student_id', $pema->student_id)->sole()->forceFill(['is_primary' => false])->save();
    rmGuardian($pema, GuardianRole::Mother, '+97517000002', primary: true);

    // Karma: none marked; the father has no phone, so the mother. A guardian of Pema's too: one SMS each child.
    $karma = FeeEnrolments::enrol($sectionA, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    rmGuardian($karma, GuardianRole::Father, null);
    rmGuardian($karma, GuardianRole::Guardian, '+97517000004');
    $karmasMother = Guardian::factory()->create(['phone' => '+97517000003']);
    GuardianStudent::factory()->create(['guardian_id' => $karmasMother->id, 'student_id' => $karma->student_id, 'role' => GuardianRole::Mother]);
    // Dawa: the primary guardian has no phone; no other guardian is sent it (review M1, the family's nominee only).
    $dawa = FeeEnrolments::enrol($sectionA, 'Dawa');
    FeeDues::generate($dawa, '2026-03-01');
    rmGuardian($dawa, GuardianRole::Mother, null, primary: true);
    rmGuardian($dawa, GuardianRole::Guardian, '+97577000005');
    // Sonam: no guardian with a phone: no SMS, recorded.
    $sonam = FeeEnrolments::enrol($sectionA, 'Sonam');
    FeeDues::generate($sonam, '2026-03-01');
    rmGuardian($sonam, GuardianRole::Father, null);

    $counts = rmRun('2026-03-13');

    $to = array_column(fakeSms()->sent, 'to');
    sort($to);
    $none = FeeReminder::query()->where('student_id', $sonam->student_id)->sole();
    expect($to)->toBe(['+97517000002', '+97517000003'])
        ->and($counts)->toMatchArray(['in_arrears' => 4, 'due' => 4, 'sent' => 2, 'skipped_no_phone' => 2])
        ->and(FeeReminder::query()->where('student_id', $dawa->student_id)->sole()->outcome)->toBe(ReminderOutcome::SkippedNoPhone)
        ->and($none->outcome)->toBe(ReminderOutcome::SkippedNoPhone)
        ->and($none->guardian_id)->toBeNull()
        ->and($none->delivery_id)->toBeNull()
        ->and(FeeReminder::query()->where('student_id', $karma->student_id)->sole()->guardian_id)->toBe($karmasMother->id)
        ->and(ReminderRecipient::forStudents([$karma->student_id])[$karma->student_id]->phone)->toBe('+97517000003');

    // The step is taken even with no phone: Sonam gets no row a day.
    rmRun('2026-03-14');
    expect(FeeReminder::query()->where('student_id', $sonam->student_id)->count())->toBe(1)
        ->and(inSchool($school, fn (): int => FeeReminder::query()->count()))->toBe(4);
});

it('stops at the cap and says so', function (): void {
    ['school' => $school, 'section' => $section] = rmSchool();
    $students = [];
    foreach (['Karma', 'Dawa'] as $first) {
        $students[$first] = $enrolment = FeeEnrolments::enrol($section, $first);
        FeeDues::generate($enrolment, '2026-03-01');
        rmGuardian($enrolment, GuardianRole::Mother, '+9751700001'.count($students), primary: true);
    }
    $school->forceFill(['sms_monthly_cap' => 1])->save();

    $counts = rmRun('2026-03-13');

    // In student id order: the first is sent, the second meets the cap and the run stops, the third is not tried.
    $order = Student::query()->whereIn('first_name', ['Pema', 'Karma', 'Dawa'])->orderBy('id')->pluck('first_name')->all();
    $stopped = FeeReminder::query()->where('outcome', ReminderOutcome::SkippedCap)->sole();
    expect(fakeSms()->sent)->toHaveCount(1)
        ->and(rmRows())->toBe([['2026-03-13', $order[0], 1, 'sent'], ['2026-03-13', $order[1], 1, 'skipped_cap']])
        ->and($counts)->toMatchArray(['in_arrears' => 3, 'due' => 3, 'sent' => 1, 'skipped_cap' => 1, 'stopped_at_cap' => true])
        // The skipped delivery is kept with its reminder (carry 7: SmsCapReached caught inside the student's
        // transaction, which commits), and named by it.
        ->and(NotificationDelivery::query()->findOrFail($stopped->delivery_id)->status)->toBe(DeliveryStatus::SkippedCap)
        ->and(AuditEvent::query()->where('action', 'fees.reminder.run')->sole()->after)->toMatchArray(['as_of' => '2026-03-13', 'sent' => 1, 'skipped_cap' => 1, 'stopped_at_cap' => true]);

    // Needs attention says so: one row, and the accountant's home counts it.
    $listed = NeedsAttention::capStopped()->get();
    expect($listed->pluck('id')->all())->toBe([$stopped->id])
        ->and(NeedsAttention::counts()['cap'] ?? null)->toBe(1)
        ->and(collect(app(AttentionHomeCard::class)->items(AccessContext::current() ?? throw new LogicException('no access')))->firstWhere('label', __('fees.attention.home.cap'))['count'] ?? null)->toBe(1);

    // The next day, still at the cap: stopped again at the first owed (its step was not taken). The tab lists the
    // students of the latest stopped run only, not one row a day (review M5).
    rmRun('2026-03-14');
    expect(FeeReminder::query()->where('outcome', ReminderOutcome::SkippedCap)->count())->toBe(2)
        ->and(NeedsAttention::counts()['cap'] ?? null)->toBe(1)
        ->and(NeedsAttention::capStopped()->sole()->reminder_date->toDateString())->toBe('2026-03-14');

    // The owner raises the cap: the steps owed are sent, and nothing is listed any more.
    $school->forceFill(['sms_monthly_cap' => 10])->save();
    rmRun('2026-03-15');
    expect(fakeSms()->sent)->toHaveCount(3)
        ->and(NeedsAttention::counts()['cap'] ?? null)->toBe(0);
});

it('a student who paid this morning gets none', function (): void {
    ['pema' => $pema] = rmSchool();
    rmAt('2026-03-13', '08:00');
    FeePayments::record([[$pema->student_id, 14_000]], on: '2026-03-13');

    $counts = rmRun('2026-03-13');

    expect(fakeSms()->sent)->toBe([])
        ->and(FeeReminder::query()->count())->toBe(0)
        ->and($counts)->toMatchArray(['in_arrears' => 0, 'due' => 0, 'sent' => 0]);
});

it('running the job twice sends nothing twice', function (): void {
    ['school' => $school] = rmSchool();
    rmAt('2026-03-13', '09:59');
    expect(SendFeeRemindersJob::isDue())->toBeFalse();

    rmAt('2026-03-13');
    expect(SendFeeRemindersJob::isDue())->toBeTrue();
    SendFeeRemindersJob::dispatch();
    SendFeeRemindersJob::dispatch();
    // And the Action itself, run again the same day: the day's row stands, nothing is sent.
    $again = app(SendFeeReminders::class)->handle(app(SchoolClock::class)->today());

    expect(fakeSms()->sent)->toHaveCount(1)
        ->and(FeeReminder::query()->count())->toBe(1)
        ->and(SendFeeRemindersJob::isDue())->toBeFalse()
        ->and($again)->toMatchArray(['in_arrears' => 1, 'due' => 0, 'sent' => 0])
        ->and(AuditEvent::query()->where('action', 'fees.reminder.run')->count())->toBe(2);

    // Switched off: never due.
    rmAt('2026-03-20');
    expect(SendFeeRemindersJob::isDue())->toBeTrue();
    app(SaveReminderSettings::class)->handle(false, '3, 10, 20', 30, '10:00', ReminderText::DEFAULT, 'sms');
    expect(SendFeeRemindersJob::isDue())->toBeFalse()
        ->and(app(SendFeeReminders::class)->handle(app(SchoolClock::class)->today()))->toMatchArray(['enabled' => false, 'sent' => 0]);
});

it('leaves out charges waiting for a write-off or cancellation', function (): void {
    ['pema' => $pema] = rmSchool();
    FeeDues::generate($pema, '2026-04-01');
    $march = FeeCharge::query()->where('enrolment_id', $pema->id)->where('covers_from', '2026-03-01')->sole();
    $april = FeeCharge::query()->where('enrolment_id', $pema->id)->where('covers_from', '2026-04-01')->sole();

    // March's write-off waits for the principal: arrears count from April's due day (10 April), April alone.
    app(RequestWriteOff::class)->handle($march, Money::ngultrum(14_000), 'The family left the country');
    rmAt('2026-04-13');
    expect(StudentsInArrears::on(app(SchoolClock::class)->today()))->toEqual([$pema->student_id => ['amount' => Money::ngultrum(14_000), 'since' => CarbonImmutable::parse('2026-04-10')]]);
    rmRun('2026-04-13');
    expect(rmRows())->toBe([['2026-04-13', 'Pema', 1, 'sent']])
        ->and(fakeSms()->sent[0]['message'])->toContain('Nu. 14,000 for Pema are overdue since 10 Apr.');

    // April's too: nothing left in arrears.
    app(RequestWriteOff::class)->handle($april, Money::ngultrum(14_000), 'The family left the country');
    expect(StudentsInArrears::on(app(SchoolClock::class)->today()))->toBe([]);
});

it('opening arrears get no reminder unless the school asks', function (): void {
    ['pema' => $pema] = rmSchool();
    // An opening balance's charge as C15 will bring it in, without its journal (no Action posts one yet).
    ChecksBooksAfterEach::leaveUnchecked('an opening balance charge made without its journal, which C15 posts');
    FeeCharge::factory()->create(['enrolment_id' => $pema->id, 'source' => ChargeSource::Opening, 'issued_on' => '2026-03-01', 'due_on' => '2026-03-01', 'amount' => Money::ngultrum(5_000)]);

    // On 4 March only the opening arrears are overdue (March's tuition is due on the 10th).
    rmRun('2026-03-04');
    expect(fakeSms()->sent)->toBe([]);

    app(SaveSetting::class)->handle('fees.opening_arrears_reminders', true);
    app()->forgetInstance(Settings::class);
    rmRun('2026-03-05');
    expect(rmRows())->toBe([['2026-03-05', 'Pema', 1, 'sent']])
        ->and(fakeSms()->sent[0]['message'])->toContain('Nu. 5,000 for Pema are overdue since 1 Mar.');
});

it('the text holds only the first name and the amount', function (): void {
    ['pema' => $pema] = rmSchool();
    SchoolSetting::factory()->create(['key' => 'school.short_name', 'value' => 'Druk School']);

    rmRun('2026-03-13');

    expect(rmSent())->toBe([
        '+97517000001: Dear parent, fees of Nu. 14,000 for Pema are overdue since 10 Mar. Please pay and share the journal number with the accounts office. Druk School',
    ]);
    $text = fakeSms()->sent[0]['message'];
    $row = FeeReminder::query()->sole();
    expect($text)->not->toContain('Dorji')
        ->and($text)->not->toContain('V')
        ->and($row->overdue_amount)->toEqual(Money::ngultrum(14_000))
        ->and($row->oldest_due_on->toDateString())->toBe('2026-03-10');

    // An amount in chhetrum keeps them; a day of another year names the year.
    expect(ReminderText::render(ReminderText::DEFAULT, Money::chhetrum(1_400_050), 'Pema', CarbonImmutable::parse('2025-12-10'), CarbonImmutable::parse('2026-01-05'), 'Druk School'))
        ->toBe('Dear parent, fees of Nu. 14,000.50 for Pema are overdue since 10 Dec 2025. Please pay and share the journal number with the accounts office. Druk School');
});

it('keeps the default text to one SMS for a first name of 11 letters and a short name of 20 (G16)', function (): void {
    $sms = app(SmsChannel::class);
    $text = fn (string $first, string $amount = '14000.00'): string => ReminderText::render(ReminderText::DEFAULT, Money::parse($amount), $first, CarbonImmutable::parse('2026-09-10'), CarbonImmutable::parse('2026-09-20'), str_repeat('S', 20));

    expect($sms->segments($text(str_repeat('a', 11))))->toBe(1)
        ->and($sms->segments($text(str_repeat('a', 12))))->toBe(2)
        // Nu. 168,000 (a year's tuition) leaves 10.
        ->and($sms->segments($text(str_repeat('a', 10), '168000.00')))->toBe(1)
        ->and($sms->segments($text(str_repeat('a', 11), '168000.00')))->toBe(2);
});

it('saves the reminder settings for the accountant or the money settings, and checks them', function (): void {
    ['school' => $school] = rmSchool();
    $save = fn (string $days = '5, 12', int $repeat = 14, string $at = '09:00', string $template = 'Fees of Nu. {amount} for {first_name} are due. {school_short_name}') => app(SaveReminderSettings::class)->handle(true, $days, $repeat, $at, $template, 'sms');

    // The principal holds settings.money.manage (design 6.1): either permission will do.
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Principal));
    $save();
    $settings = app(Settings::class);
    expect($settings->get('fees.reminders.days'))->toBe(['5', '12'])
        ->and($settings->int('fees.reminders.repeat_days'))->toBe(14)
        ->and($settings->string('fees.reminders.send_at'))->toBe('09:00')
        ->and($settings->string('fees.reminders.template'))->toBe('Fees of Nu. {amount} for {first_name} are due. {school_short_name}');

    // A facilitator, and support, may not.
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Facilitator));
    expect(fn () => $save('7'))->toThrow(AuthorizationException::class);
    ActsInSchool::asSupport($school);
    expect(fn () => $save('7'))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Accountant));
    expect(app(Settings::class)->get('fees.reminders.days'))->toBe(['5', '12']);

    $refusal = function (Closure $save): string {
        try {
            $save();
        } catch (FieldError $e) {
            return $e->field.'|'.$e->messageKey;
        }

        return 'saved';
    };
    expect($refusal(fn () => $save('10, 3')))->toBe('days|fees.reminders.days_invalid')
        ->and($refusal(fn () => $save('3, 3')))->toBe('days|fees.reminders.days_invalid')
        ->and($refusal(fn () => $save('0, 3')))->toBe('days|fees.reminders.days_invalid')
        ->and($refusal(fn () => $save('three')))->toBe('days|fees.reminders.days_invalid')
        ->and($refusal(fn () => $save('')))->toBe('days|fees.reminders.days_invalid')
        ->and($refusal(fn () => $save(repeat: 0)))->toBe('repeat_days|fees.reminders.repeat_invalid')
        ->and($refusal(fn () => $save(at: '25:00')))->toBe('send_at|fees.reminders.send_at_invalid')
        // A whole hour only: the run is queued on the hour (review I1).
        ->and($refusal(fn () => $save(at: '10:30')))->toBe('send_at|fees.reminders.send_at_invalid')
        // At most ten days, as the setting's own rule (review M9).
        ->and($refusal(fn () => $save('1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11')))->toBe('days|fees.reminders.days_invalid')
        ->and($refusal(fn () => $save(template: 'Fees for {full_name}')))->toBe('template|fees.reminders.template_placeholder')
        ->and($refusal(fn () => $save(template: '  ')))->toBe('template|fees.reminders.template_required')
        ->and($refusal(fn () => $save('1, 2, 3, 4, 5, 6, 7, 8, 9, 10')))->toBe('saved')
        ->and($refusal(fn () => $save('3,10 , 20')))->toBe('saved')
        ->and(app(Settings::class)->get('fees.reminders.days'))->toBe(['3', '10', '20']);
});

it('calls in arrears what ChargeStatus calls overdue, with the same grace days (C12 carry)', function (): void {
    ['pema' => $pema, 'section' => $section] = rmSchool();
    FeeDues::generate($pema, '2026-06-01');
    // Pema: March to June charged, Nu. 20,000 paid (March, and Nu. 6,000 of April). Karma: March only, nothing paid.
    FeePayments::record([[$pema->student_id, 20_000]]);
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');

    $overdue = function (string $studentId, int $grace): Money {
        $today = app(SchoolClock::class)->today();
        $owed = Money::zero();
        foreach (FeeCharge::query()->where('student_id', $studentId)->get() as $charge) {
            $facts = ChargeFactsReader::facts($charge);
            if (ChargeStatus::of($facts, $today, $grace) === ChargeState::Overdue) {
                $owed = $owed->plus($charge->amount->minus(Money::sum(array_map(fn ($a): Money => $a->amount, $facts->adjustments)))->minus(Money::sum(array_map(fn ($a): Money => $a->amount, $facts->allocations))));
            }
        }

        return $owed;
    };

    foreach ([0, 3] as $grace) {
        if ($grace > 0) {
            app(SaveSetting::class)->handle('fees.grace_days', $grace);
        }
        // Around April's and May's due days (10th), and the day before Karma's March one passes with grace.
        foreach (['2026-03-12', '2026-03-13', '2026-04-10', '2026-04-11', '2026-04-14', '2026-05-13', '2026-05-14', '2026-07-01'] as $day) {
            rmAt($day);
            $arrears = StudentsInArrears::on(app(SchoolClock::class)->today());
            foreach ([$pema->student_id, $karma->student_id] as $id) {
                $expected = $overdue($id, $grace);
                expect(($arrears[$id]['amount'] ?? Money::zero())->chhetrum)->toBe($expected->chhetrum, "{$day}, grace {$grace}")
                    ->and(isset($arrears[$id]))->toBe($expected->isPositive());
            }
        }
    }
});

it('keeps the steps taken when the school changes its days (review M4)', function (): void {
    rmSchool();
    foreach (['2026-03-13', '2026-03-20', '2026-03-30', '2026-04-29'] as $day) {
        rmRun($day);
    }
    app(SaveReminderSettings::class)->handle(true, '7, 14', 30, '10:00', ReminderText::DEFAULT, 'sms');

    // Day 60 (9 May): the latest step of 7, 14 then every 30 is day 44, taken by 29 April's. Day 74 (23 May) is next.
    rmRun('2026-05-09');
    rmRun('2026-05-22');
    expect(fakeSms()->sent)->toHaveCount(4);
    rmRun('2026-05-23');
    expect(fakeSms()->sent)->toHaveCount(5)
        ->and(FeeReminder::query()->orderByDesc('reminder_date')->first()?->reminder_date->toDateString())->toBe('2026-05-23');
});

it('never sends a family two reminders within seven days (review M3)', function (): void {
    rmSchool();
    // First seen on day 9 (reminders were off): step 1. Step 2 falls due the next day, and waits for the 26th.
    rmRun('2026-03-19');
    rmRun('2026-03-20');
    rmRun('2026-03-25');
    expect(rmRows())->toBe([['2026-03-19', 'Pema', 1, 'sent']]);
    rmRun('2026-03-26');
    expect(rmRows())->toBe([['2026-03-19', 'Pema', 1, 'sent'], ['2026-03-26', 'Pema', 2, 'sent']]);
});

it('runs from the school\'s whole hour, late in the evening too (review I1)', function (): void {
    rmSchool();
    app(SaveReminderSettings::class)->handle(true, '3, 10, 20', 30, '23:00', ReminderText::DEFAULT, 'sms');

    rmAt('2026-03-13', '22:59');
    expect(SendFeeRemindersJob::isDue())->toBeFalse();
    rmAt('2026-03-13', '23:00');
    expect(SendFeeRemindersJob::isDue())->toBeTrue();
});

it('sends no reminder to a leaver waiting to be settled, and reminds a settled one for the months attended (review I2)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    $school->forceFill(['sms_monthly_cap' => 100])->save();
    rmGuardian($pema, GuardianRole::Father, '+97517000001', primary: true);
    rmBySms();
    // March to June charged (Nu. 14,000 each); she leaves on 10 April: May and June are to be settled.
    FeeDues::generate($pema, '2026-06-01');
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-10'], Student::query()->findOrFail($pema->student_id));
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    expect(NeedsAttention::leavers())->toBe([$fe->id]);

    rmRun('2026-11-15');
    expect(fakeSms()->sent)->toBe([])
        ->and(StudentsInArrears::on(app(SchoolClock::class)->today()))->toBe([]);

    // Settled (May and June cancelled, by the principal where needed): what she owes for March and April is reminded.
    app(SettleLeaver::class)->handle($fe, 'Left on 10 April');
    foreach (FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->get() as $request) {
        FeeCancellations::approve($school, $request, $principal, $accountant);
    }
    expect(NeedsAttention::leavers())->toBe([]);
    rmRun('2026-11-16');
    expect(rmRows())->toHaveCount(1)
        ->and(FeeReminder::query()->sole()->overdue_amount)->toEqual(Money::ngultrum(28_000))
        ->and(fakeSms()->sent[0]['message'])->toContain('Nu. 28,000 for Pema');
});

it('leaves out a charge with a cancellation request waiting too', function (): void {
    ['pema' => $pema] = rmSchool();
    $march = FeeCharge::query()->where('enrolment_id', $pema->id)->sole();

    // Older than its issue month and paid nothing: the cancellation waits for the principal (design 6.3).
    $request = app(CancelCharge::class)->handle($march, null, null, 'Charged in error');
    expect($request)->toBeInstanceOf(FeeAdjustmentRequest::class);
    rmRun('2026-03-13');
    expect(fakeSms()->sent)->toBe([])
        ->and(StudentsInArrears::on(app(SchoolClock::class)->today()))->toBe([]);
});

it('records a send that fails as failed, and sends it the next run (review M11)', function (): void {
    rmSchool();
    // The SMS channel cannot price the text: the Notifier throws before it writes or queues anything.
    config(['sms.segment_cost_amount' => -1]);
    $counts = rmRun('2026-03-13');
    $failed = FeeReminder::query()->sole();
    expect($counts)->toMatchArray(['sent' => 0, 'failed' => 1])
        ->and($failed->outcome)->toBe(ReminderOutcome::Failed)
        ->and($failed->guardian_id)->not->toBeNull()
        ->and($failed->delivery_id)->toBeNull()
        ->and(NotificationDelivery::query()->count())->toBe(0)
        ->and(fakeSms()->sent)->toBe([]);

    // Owed again the next run, which sends it.
    config(['sms.segment_cost_amount' => 0]);
    rmRun('2026-03-14');
    expect(rmRows())->toBe([['2026-03-13', 'Pema', 1, 'failed'], ['2026-03-14', 'Pema', 1, 'sent']]);
});

it('reports an error with one student, counts it failed, and goes on to the rest (review M2)', function (): void {
    ['pema' => $pema, 'section' => $section] = rmSchool();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    rmGuardian($karma, GuardianRole::Mother, '+97517000002', primary: true);
    // Writing Pema's reminder fails (a constraint, bad data): her transaction is rolled back, nothing of her kept.
    $refuse = new ArrayObject(['on' => true]);
    FeeReminder::creating(function (FeeReminder $row) use ($pema, $refuse): void {
        if ($refuse['on'] === true && $row->student_id === $pema->student_id) {
            throw new RuntimeException('A row the database refused.');
        }
    });

    $counts = rmRun('2026-03-13');
    $refuse['on'] = false;

    expect($counts)->toMatchArray(['due' => 2, 'sent' => 1, 'failed' => 1])
        ->and(rmRows())->toBe([['2026-03-13', 'Karma', 1, 'sent']])
        ->and(array_column(fakeSms()->sent, 'to'))->toBe(['+97517000002'])
        ->and(NotificationDelivery::query()->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'fees.reminder.run')->sole()->after)->toMatchArray(['sent' => 1, 'failed' => 1]);

    // The next run reminds her.
    rmRun('2026-03-14');
    expect(FeeReminder::query()->where('student_id', $pema->student_id)->sole()->outcome)->toBe(ReminderOutcome::Sent);
});

it('audits a timed-out run with the counts it had reached (review M12)', function (): void {
    ['school' => $school] = rmSchool();
    rmAt('2026-03-13');
    $job = new SendFeeRemindersJob;
    SendFeeRemindersJob::$progress = ['as_of' => '2026-03-13', 'due' => 40, 'sent' => 12];
    ActsInSchool::none();

    $job->failed(new TimeoutExceededException('timed out'));

    $events = inSchool($school, fn () => AuditEvent::query()->where('action', SendFeeRemindersJob::FAILED)->get());
    expect($events)->toHaveCount(1)
        ->and($events[0]?->after)->toMatchArray(['as_of' => '2026-03-13', 'sent' => 12, 'error' => TimeoutExceededException::class])
        ->and(SendFeeRemindersJob::$progress)->toBeNull();
});

it('never has two guardians marked primary to pick between: the database keeps one per student (C13 review N3)', function (): void {
    ['pema' => $pema] = rmSchool();
    $mother = Guardian::factory()->create(['phone' => '+97517000008']);

    // rmSchool's father is Pema's primary guardian; a second primary is refused, so the pick is never a toss-up.
    expect(fn () => GuardianStudent::factory()->create(['guardian_id' => $mother->id, 'student_id' => $pema->student_id, 'role' => GuardianRole::Mother, 'is_primary' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
    GuardianStudent::factory()->create(['guardian_id' => $mother->id, 'student_id' => $pema->student_id, 'role' => GuardianRole::Mother, 'is_primary' => false]);
    expect(ReminderRecipient::forStudents([$pema->student_id])[$pema->student_id]->phone)->toBe('+97517000001');
});

it('reads who waits to be settled once per run, not once per student (C13 review N2)', function (): void {
    ['section' => $section] = rmSchool();
    foreach (['Karma', 'Dawa'] as $name) {
        $enrolment = FeeEnrolments::enrol($section, $name);
        FeeDues::generate($enrolment, '2026-03-01');
        rmGuardian($enrolment, GuardianRole::Father, '+9751700000'.strlen($name));
    }
    $leaverReads = 0;
    DB::listen(function ($query) use (&$leaverReads): void {
        $leaverReads += str_contains($query->sql, "coalesce(enrolments.left_on, enrolments.leaving_on)) + interval '1 month'") ? 1 : 0;
    });

    // Three students owed their first step on 13 March: three SMS, and the leavers read once.
    expect(rmRun('2026-03-13')['sent'])->toBe(3)
        ->and($leaverReads)->toBe(1);
});

it('asks only for what the advance the family may use leaves overdue (review I1)', function (): void {
    ['school' => $school, 'pema' => $pema] = rmSchool();
    $accountant = auth()->user() ?? throw new LogicException('FeePayments::school() signs the accountant in.');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    // March tuition paid on 12 March, then the allocation released: Nu. 14,000 held in advance, March owed again.
    rmAt('2026-03-12');
    FeePayments::record([[$pema->student_id, 14_000]]);
    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->sole(), 'Paid for the wrong month');
    $line = FeeAllocation::query()->whereNull('releases_allocation_id')->sole()->line;
    $arrears = fn (): array => array_map(fn (array $row): string => $row['amount']->format(), StudentsInArrears::on(CarbonImmutable::parse('2026-03-13')));

    // All of it asked back: the money waits for the refund, so March is overdue in full.
    $refund = FeeRefunds::request($line, 14_000);
    expect($arrears())->toBe([$pema->student_id => 'Nu. 14,000.00']);

    // The refund rejected: the advance covers March, and nobody is texted for money the school holds.
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectRefund::class)->handle($refund, 'Not paid twice'));
    expect($arrears())->toBe([])
        ->and(rmRun('2026-03-13'))->toMatchArray(['in_arrears' => 0, 'sent' => 0])
        ->and(fakeSms()->sent)->toBe([]);

    // Part of it asked back again: what the rest leaves is what the SMS asks for.
    rmAt('2026-03-13', '09:00');
    FeeRefunds::request($line, 8_000);
    expect($arrears())->toBe([$pema->student_id => 'Nu. 8,000.00'])
        ->and(rmRun('2026-03-13')['sent'])->toBe(1)
        ->and(rmSent()[0])->toContain('Nu. 8,000')
        ->and(FeeReminder::query()->sole()->overdue_amount->format())->toBe('Nu. 8,000.00');
});

it('records nothing as sent and says so while no SMS gateway is set up (phase C review I5)', function (): void {
    rmSchool();
    // The production binding: the log driver is the only one there is, and production refuses it.
    app()->forgetInstance(SmsSender::class);
    config(['sms.driver' => 'log']);
    app()->detectEnvironment(fn (): string => 'production');
    rmAt('2026-03-13');

    $counts = rmRun('2026-03-13');

    expect($counts)->toMatchArray(['enabled' => true, 'no_gateway' => true, 'in_arrears' => 0, 'due' => 0, 'sent' => 0, 'failed' => 0])
        ->and(FeeReminder::query()->count())->toBe(0)
        ->and(NotificationDelivery::query()->count())->toBe(0)
        ->and(fakeSms()->sent)->toBe([])
        ->and(AuditEvent::query()->where('action', ReminderOutcome::RUN_AUDIT)->sole()->after)->toMatchArray(['no_gateway' => true, 'sent' => 0])
        // The job runs it without failing.
        ->and(fn () => SendFeeRemindersJob::dispatchSync())->not->toThrow(Throwable::class);
});

it('reports a failure by its class and the student only, never a phone a query carried (phase C review M10)', function (): void {
    ['pema' => $pema, 'section' => $section] = rmSchool();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    rmGuardian($karma, GuardianRole::Mother, '+97517000002', primary: true);
    Exceptions::fake();
    // Pema's delivery insert fails, and Karma's reminder row: each error's message holds the guardian's phone, as a
    // QueryException's bindings would.
    NotificationDelivery::creating(function (NotificationDelivery $row): void {
        if ($row->to_value === '+97517000001') {
            throw new RuntimeException('insert into notification_deliveries values (+97517000001)');
        }
    });
    FeeReminder::creating(function (FeeReminder $row) use ($karma): void {
        if ($row->student_id === $karma->student_id) {
            throw new RuntimeException('insert into fee_reminders values (+97517000002)');
        }
    });

    expect(rmRun('2026-03-13'))->toMatchArray(['due' => 2, 'failed' => 2]);

    Exceptions::assertReportedCount(2);
    Exceptions::assertNotReported(fn (Throwable $e): bool => str_contains($e->getMessage(), '+975') || $e->getPrevious() !== null || ! $e instanceof ScrubbedFailure);
    Exceptions::assertReported(fn (ScrubbedFailure $e): bool => str_contains($e->getMessage(), $pema->student_id) && str_contains($e->getMessage(), RuntimeException::class));
    Exceptions::assertReported(fn (ScrubbedFailure $e): bool => str_contains($e->getMessage(), $karma->student_id));
});

it('asks who may save the reminder settings before reading them, and names the limits in each refusal', function (): void {
    ['school' => $school] = rmSchool();
    $save = fn (string $days = '5', int $repeat = 14, string $template = 'Fees for {first_name}') => app(SaveReminderSettings::class)->handle(true, $days, $repeat, '09:00', $template, 'sms');
    $refusal = function (Closure $save): array|string {
        try {
            $save();
        } catch (FieldError $e) {
            return [$e->field, $e->messageKey, $e->replace];
        }

        return 'saved';
    };

    // Asked first: a facilitator learns nothing of the input, a bad one included.
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Facilitator));
    expect(fn () => $save('0'))->toThrow(AuthorizationException::class)
        ->and(fn () => $save(repeat: 0))->toThrow(AuthorizationException::class);

    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Accountant));
    $placeholders = implode(', ', ReminderText::PLACEHOLDERS);
    expect($refusal(fn () => $save('0')))->toBe(['days', 'fees.reminders.days_invalid', ['max' => '10']])
        ->and($refusal(fn () => $save(repeat: 0)))->toBe(['repeat_days', 'fees.reminders.repeat_invalid', ['max' => '365']])
        ->and($refusal(fn () => $save(repeat: 366)))->toBe(['repeat_days', 'fees.reminders.repeat_invalid', ['max' => '365']])
        ->and($refusal(fn () => $save(template: str_repeat('a', 481))))->toBe(['template', 'fees.reminders.template_required', ['max' => '480']])
        ->and($refusal(fn () => $save(template: '{x}')))->toBe(['template', 'fees.reminders.template_placeholder', ['placeholders' => $placeholders]])
        // The bounds themselves are taken.
        ->and($refusal(fn () => $save(repeat: 1)))->toBe('saved')
        ->and(app(Settings::class)->int('fees.reminders.repeat_days'))->toBe(1)
        ->and($refusal(fn () => $save(repeat: 365)))->toBe('saved')
        ->and(app(Settings::class)->int('fees.reminders.repeat_days'))->toBe(365)
        ->and($refusal(fn () => $save(template: str_repeat('a', 480))))->toBe('saved')
        ->and(mb_strlen(app(Settings::class)->string('fees.reminders.template')))->toBe(480);
});

it('leaves out a leaver waiting to be settled and goes on to the students after them', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    // Pema (the first by id) leaves with May and June to settle; Karma, enrolled after her, owes March.
    FeeDues::generate($pema, '2026-06-01');
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-10'], Student::query()->findOrFail($pema->student_id));
    $karma = FeeEnrolments::enrol(Section::query()->firstOrFail(), 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    expect($pema->student_id < $karma->student_id)->toBeTrue();

    expect(array_keys(StudentsInArrears::on(app(SchoolClock::class)->today())))->toBe([$karma->student_id]);
});

it('counts as overdue only what is owed, to the last chhetrum, from the oldest charge still owed', function (): void {
    ['pema' => $pema] = rmSchool();
    FeeDues::generate($pema, '2026-04-01');
    // March paid in full, April all but one chhetrum (paid oldest first).
    FeePayments::record([[$pema->student_id, 14_000]], ref: 'MB-7001');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::parse('13999.99'))], ref: 'MB-7002');

    expect(StudentsInArrears::on(app(SchoolClock::class)->today()))
        ->toEqual([$pema->student_id => ['amount' => Money::chhetrum(1), 'since' => CarbonImmutable::parse('2026-04-10')]]);
});

it('reads the stored reminder days as whole days in rising order, and refuses days that fall back', function (): void {
    rmSchool();
    $store = function (array $days): void {
        SchoolSetting::query()->where('key', 'fees.reminders.days')->delete();
        SchoolSetting::factory()->create(['key' => 'fees.reminders.days', 'value' => $days]);
        app(Settings::class)->forget();
    };

    $store(['3', '10', '20']);
    expect(app(ReminderSettings::class)->days())->toBe([3, 10, 20]);
    // Days that fall back were never saved through the screen: read, they stop the run rather than guess.
    $store(['10', '3']);
    expect(fn () => app(ReminderSettings::class)->days())->toThrow(LogicException::class, 'not ascending')
        // With nobody in arrears the days are not read: nobody is due, and nothing stops.
        ->and(app(SendFeeReminders::class)->due(app(SchoolClock::class)->today(), []))->toBe([]);

    expect(ReminderSettings::parseDays(['3', '10', '5']))->toBeNull()
        ->and(ReminderSettings::parseDays(['3', '10', '11']))->toBe([3, 10, 11])
        // The {...} words of a text that are not placeholders, each once, as a list.
        ->and(ReminderText::unknownPlaceholders('{amount} {x} {first_name} {y} {x}'))->toBe(['{x}', '{y}']);
});
