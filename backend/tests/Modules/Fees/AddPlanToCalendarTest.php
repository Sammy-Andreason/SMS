<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\AddPlanToCalendar;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecreateFeeCalendar;
use App\Modules\Fees\Actions\SaveInstalment;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SetPlanForMany;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\Calendar;
use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Support\CalendarUse;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRace;
use Tests\Support\RaceHolder;

/*
 * A plan added to a year whose fee calendar is in use, and no student put on a plan the year cannot bill (pilot plan
 * F1.2; spec 5; Review Focus 5; rulings R25, R41). The year "made before quarterly existed" is built as F1.1's R144
 * built it: a new calendar's four quarterly rows deleted while unused, then a monthly payer charged March to November,
 * so the calendar is used and can no longer be recreated. The schedule is FeeDues' (tuition Nu. 14,000 a month).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school with a fifteen-row calendar in use: Pema, monthly, charged as of today.
 *
 * @return array{school: School, year: AcademicYear, accountant: User, section: Section, pema: Enrolment}
 */
function apcOldYear(): array
{
    $fixture = FeeDues::school();
    FeePlanInstalment::query()->where('plan', FeePlan::Quarterly)->get()->each(fn (FeePlanInstalment $row) => $row->delete());
    $pema = FeeEnrolments::enrol($fixture['section']);
    FeeDues::generate($pema, '2026-11-15');
    expect(FeePlanInstalment::query()->count())->toBe(15)
        ->and(app(CalendarUse::class)->usedRowIds($fixture['year']))->not->toBe([]);

    return [...$fixture, 'pema' => $pema];
}

/**
 * Every row of $year as "plan seq: covers_from..covers_to issued issue_on due due_on", by plan then seq.
 *
 * @return array<string, string> by row id
 */
function apcRows(AcademicYear $year, ?FeePlan $plan = null): array
{
    return FeePlanInstalment::query()->where('academic_year_id', $year->id)->when($plan !== null, fn ($query) => $query->where('plan', $plan))
        ->orderBy('plan')->orderBy('seq')->get()
        ->mapWithKeys(fn (FeePlanInstalment $row): array => [$row->id => "{$row->plan->value} {$row->seq}: {$row->covers_from->toDateString()}..{$row->covers_to->toDateString()} issued {$row->issue_on->toDateString()} due {$row->due_on->toDateString()}"])
        ->all();
}

/** $action's refusal as "field|key: message", or null. */
function apcRefused(Closure $action): ?string
{
    try {
        $action();
    } catch (FieldError $e) {
        return "{$e->field}|{$e->messageKey}: {$e->message()}";
    }

    return null;
}

it('adds the four quarterly rows to a year made before quarterly existed, though charges already use other rows of the year', function (): void {
    ['year' => $year] = apcOldYear();
    $before = apcRows($year);
    expect(refusedWith(fn () => app(RecreateFeeCalendar::class)->handle($year, null)))->toBe('form|fees.calendar.used');

    app(AddPlanToCalendar::class)->handle($year, FeePlan::Quarterly);

    $after = apcRows($year);
    // The fifteen kept as they were, ids and dates; four quarterly rows beside them.
    expect(array_intersect_key($after, $before))->toBe($before)
        ->and(array_values(apcRows($year, FeePlan::Quarterly)))->toBe([
            'quarterly 1: 2026-03-01..2026-05-31 issued 2026-03-01 due 2026-03-10',
            'quarterly 2: 2026-06-01..2026-08-31 issued 2026-06-01 due 2026-06-10',
            'quarterly 3: 2026-09-01..2026-11-30 issued 2026-09-01 due 2026-09-10',
            'quarterly 4: 2026-12-01..2027-02-28 issued 2026-12-01 due 2026-12-10',
        ])
        ->and($after)->toHaveCount(19);
});

it('writes them as the default calendar would, the last issue month applied, and audits four fees.instalment.created', function (): void {
    ['year' => $year] = apcOldYear();
    // November: the quarter starting in December is billed in November (DefaultCalendar), the stored choice read.
    app(SaveSetting::class)->handle('fees.calendar.last_issue_month', 11);
    $created = AuditEvent::query()->where('action', 'fees.instalment.created')->count();
    $settingsAudits = AuditEvent::query()->where('action', 'like', 'settings.%')->count();

    app(AddPlanToCalendar::class)->handle($year, FeePlan::Quarterly);

    expect(array_values(apcRows($year, FeePlan::Quarterly)))->toBe([
        'quarterly 1: 2026-03-01..2026-05-31 issued 2026-03-01 due 2026-03-10',
        'quarterly 2: 2026-06-01..2026-08-31 issued 2026-06-01 due 2026-06-10',
        'quarterly 3: 2026-09-01..2026-11-30 issued 2026-09-01 due 2026-09-10',
        'quarterly 4: 2026-12-01..2027-02-28 issued 2026-11-01 due 2026-11-10',
    ])
        ->and(AuditEvent::query()->where('action', 'fees.instalment.created')->count() - $created)->toBe(4)
        // It saves no setting.
        ->and(AuditEvent::query()->where('action', 'like', 'settings.%')->count())->toBe($settingsAudits)
        ->and(app(Settings::class)->fresh('fees.calendar.last_issue_month')->intOrNull('fees.calendar.last_issue_month'))->toBe(11);
});

it('refuses a plan that already has rows in the year, and a year with no calendar', function (): void {
    ['school' => $school, 'year' => $year] = apcOldYear();
    $other = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);

    expect(refusedWith(fn () => app(AddPlanToCalendar::class)->handle($year, FeePlan::Monthly)))->toBe('form|fees.calendar.plan_exists')
        ->and(refusedWith(fn () => app(AddPlanToCalendar::class)->handle($other, FeePlan::Quarterly)))->toBe('form|fees.calendar.missing');
    app(AddPlanToCalendar::class)->handle($year, FeePlan::Quarterly);
    expect(refusedWith(fn () => app(AddPlanToCalendar::class)->handle($year, FeePlan::Quarterly)))->toBe('form|fees.calendar.plan_exists')
        ->and(FeePlanInstalment::query()->count())->toBe(19);

    // fees.setup.manage: the principal does not hold it.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect(fn () => app(AddPlanToCalendar::class)->handle($year, FeePlan::Annual))->toThrow(AuthorizationException::class);
});

it('writes four rows, not eight, when two adds run at the same moment', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $year = $r->march->academicYear;
        // The other add, as AddPlanToCalendar takes its lock: the year's row, then its four rows, held a second.
        $holder = RaceHolder::start('fees_add_plan_holder', <<<'PHP'
            $pdo->prepare('select id from academic_years where id = ? for update')->execute([$c['year']]);
            foreach ([[1, '2026-03-01', '2026-05-31'], [2, '2026-06-01', '2026-08-31'], [3, '2026-09-01', '2026-11-30'], [4, '2026-12-01', '2027-02-28']] as [$seq, $from, $to]) {
                $pdo->prepare("insert into fee_plan_instalments (id, school_id, academic_year_id, plan, seq, covers_from, covers_to, issue_on, due_on, created_at, updated_at) values (gen_random_uuid(), ?, ?, 'quarterly', ?, ?, ?, ?, ?, now(), now())")
                    ->execute([$c['school'], $c['year'], $seq, $from, $to, $from, substr($from, 0, 8).'10']);
            }
            echo 'added';
            PHP, ['school' => $r->school->id, 'year' => $year->id]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(AddPlanToCalendar::class)->handle($year, FeePlan::Quarterly));
        $waited = microtime(true) - $started;

        // The second add waited at the year's row, then found the first's rows: refused, not a duplicate key.
        expect($holder->output())->toBe('added')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('form|fees.calendar.plan_exists')
            ->and(FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', FeePlan::Quarterly)->count())->toBe(4);
    });
});

it('refuses SetFeePlan to quarterly in a year with no quarterly rows, naming the plan and the year, and takes it once the rows are added', function (): void {
    ['year' => $year, 'section' => $section, 'pema' => $pema] = apcOldYear();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $march = CarbonImmutable::parse('2026-03-01');

    // Path 1 of 3 (SetFeePlan): a new student, and Pema from December, her first month not charged.
    $message = 'plan|fees.enrolment.plan_not_in_calendar: The 2026 fee calendar has no quarterly instalments. Add the plan on the Calendar screen first.';
    expect(apcRefused(fn () => app(SetFeePlan::class)->handle($karma, FeePlan::Quarterly, $march)))->toBe($message)
        ->and(apcRefused(fn () => app(SetFeePlan::class)->handle($pema, FeePlan::Quarterly, CarbonImmutable::parse('2026-12-01'))))->toBe($message)
        // Nothing made: no fee enrolment for Karma, Pema still monthly only.
        ->and(FeeEnrolment::query()->where('enrolment_id', $karma->id)->exists())->toBeFalse()
        ->and(FeeEnrolmentPlan::query()->where('plan', FeePlan::Quarterly)->exists())->toBeFalse();

    app(AddPlanToCalendar::class)->handle($year, FeePlan::Quarterly);
    app(SetFeePlan::class)->handle($karma, FeePlan::Quarterly, $march);
    FeeDues::generate($karma, '2026-12-01');

    // Billed: four quarters at Nu. 42,000 (Nu. 14,000 a month); three made today, after the plan was set, and the
    // fourth on its own day, 1 December.
    expect(array_map(fn (array $row): array => [$row[1], $row[3], $row[4]], array_values(array_filter(FeeDues::rows($karma), fn (array $row): bool => $row[0] === 'TUI'))))->toBe([
        ['2026-03-01..2026-05-31', 'Nu. 42,000.00', '2026-11-15'],
        ['2026-06-01..2026-08-31', 'Nu. 42,000.00', '2026-11-15'],
        ['2026-09-01..2026-11-30', 'Nu. 42,000.00', '2026-11-15'],
        ['2026-12-01..2027-02-28', 'Nu. 42,000.00', '2026-12-01'],
    ]);
});

it('refuses SetPlanForMany for the whole batch, naming the first student whose year has no rows, and changes nobody', function (): void {
    ['section' => $section, 'pema' => $pema] = apcOldYear();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $dawa = FeeEnrolments::enrol($section, 'Dawa');
    $first = Enrolment::query()->whereIn('id', [$karma->id, $dawa->id, $pema->id])->orderBy('student_id')->with('student')->first()?->student?->fullName();
    $plans = FeeEnrolmentPlan::query()->orderBy('id')->get(['id', 'plan', 'effective_from'])->toArray();

    // Path 2 of 3 (SetPlanForMany).
    expect(apcRefused(fn () => app(SetPlanForMany::class)->handle([$karma->id, $dawa->id, $pema->id], FeePlan::Quarterly, CarbonImmutable::parse('2026-12-01'))))
        ->toBe("plan|fees.setup.plan_not_in_calendar_for: The 2026 fee calendar has no quarterly instalments, so {$first} cannot be put on that plan. Add the plan on the Calendar screen first.")
        ->and(FeeEnrolment::query()->whereIn('enrolment_id', [$karma->id, $dawa->id])->exists())->toBeFalse()
        ->and(FeeEnrolmentPlan::query()->orderBy('id')->get(['id', 'plan', 'effective_from'])->toArray())->toBe($plans);
});

it('refuses making a fee enrolment on a default plan the year has no rows for', function (): void {
    ['year' => $year, 'section' => $section, 'pema' => $pema] = apcOldYear();
    // No save can store it now (DefaultPlanGuard, F1.2 review F1): a default stored before the guard, written to its row.
    expect(apcRefused(fn () => app(SaveSetting::class)->handle('fees.default_plan', 'quarterly')))->toStartWith('fees.default_plan|fees.setup.default_plan_not_in_calendar');
    SchoolSetting::query()->create(['key' => 'fees.default_plan', 'value' => 'quarterly']);
    app(Settings::class)->forget();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $refusal = 'plan|fees.enrolment.plan_not_in_calendar: The 2026 fee calendar has no quarterly instalments. Add the plan on the Calendar screen first.';

    // Path 3 of 3 (the default plan, through EnsureFeeEnrolment): no fee enrolment is made on it.
    expect(apcRefused(fn () => FeeEnrolments::ensure($karma)))->toBe($refusal)
        ->and(FeeEnrolment::query()->where('enrolment_id', $karma->id)->exists())->toBeFalse();

    // The payment form says it on the student's line (final review B, M10); a batch plan change names the student
    // (ledger m32).
    $line = apcRefused(fn () => FeePayments::record([[$karma->student_id, 1_000]], on: '2026-11-15', ref: 'MB-APC-1'));
    expect($line)->toStartWith('lines.0.student_id|fees.enrolment.plan_not_in_calendar: The 2026 fee calendar has no quarterly instalments.')
        ->and(apcRefused(fn () => app(SetPlanForMany::class)->handle([$karma->id], FeePlan::Monthly, CarbonImmutable::parse('2026-12-01'))))
        ->toBe('plan|fees.setup.default_plan_not_in_calendar_for: The 2026 fee calendar has no quarterly instalments, the default plan, so the fees of '.$karma->student->fullName().' cannot be set up. Add the plan on the Calendar screen first.');

    // Dues generation is not silent about it: the nightly shortcut finds Karma pending, and the run is refused,
    // which the job counts. Pema, already on monthly, is billed as before.
    $context = new DuesContext;
    expect(GenerateDues::pendingAmong(new Collection([$karma->load('academicYear')]), CarbonImmutable::parse('2026-11-15'), $context)['pending'])->toBe([$karma->id])
        ->and(app(GenerateDues::class)->attempt($karma->id, CarbonImmutable::parse('2026-11-15'), $context)->refused)->toBe('fees.enrolment.plan_not_in_calendar')
        ->and(apcRefused(fn () => FeeDues::generate($karma, '2026-11-15')))->toBe($refusal)
        ->and(apcRefused(fn () => FeeDues::generate($pema, '2026-12-01')))->toBeNull();

    app(AddPlanToCalendar::class)->handle($year, FeePlan::Quarterly);
    FeeDues::generate($karma, '2026-11-15');
    expect(FeeEnrolmentPlan::query()->where('fee_enrolment_id', FeeEnrolment::query()->where('enrolment_id', $karma->id)->sole()->id)->sole()->plan)->toBe(FeePlan::Quarterly)
        ->and(count(array_filter(FeeDues::rows($karma), fn (array $row): bool => $row[0] === 'TUI')))->toBe(3);
});

it('says a default plan the year cannot bill on the student of the deposit, opening and ad hoc forms too, as the payment form does', function (): void {
    ['section' => $section] = apcOldYear();
    SchoolSetting::query()->create(['key' => 'fees.default_plan', 'value' => 'quarterly']);
    app(Settings::class)->forget();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $message = 'fees.enrolment.plan_not_in_calendar: The 2026 fee calendar has no quarterly instalments. Add the plan on the Calendar screen first.';

    // Each form's own student field (the ad hoc form picks an enrolment), never a form-level error.
    expect(apcRefused(fn () => app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $karma->student_id, Money::ngultrum(5_000), CarbonImmutable::parse('2026-11-15'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-APC-1'))))
        ->toBe("student_id|{$message}")
        ->and(apcRefused(fn () => app(RecordOpeningArrears::class)->handle($karma->student_id, null, Money::ngultrum(1_000), CarbonImmutable::parse('2026-02-10'), 'Owed in the old books')))
        ->toBe("student_id|{$message}")
        ->and(apcRefused(fn () => app(RecordOpeningArrears::class)->handle($karma->student_id, $karma->id, Money::ngultrum(1_000), CarbonImmutable::parse('2026-02-10'), 'Owed in the old books')))
        ->toBe("enrolment_id|{$message}")
        ->and(apcRefused(fn () => app(AddAdHocCharge::class)->handle($karma->student_id, $karma->id, FeeDues::head('TUI')->id, Money::ngultrum(1_000), CarbonImmutable::parse('2026-11-30'), 'Lost library book')))
        ->toBe("enrolment_id|{$message}")
        ->and(FeeEnrolment::query()->where('enrolment_id', $karma->id)->exists())->toBeFalse();
});

it('offers "Add the quarterly plan to this year" on the Calendar screen only for a plan with no rows, and only with fees.setup.manage', function (): void {
    ['school' => $school, 'year' => $year, 'accountant' => $accountant] = apcOldYear();
    $add = fn (string $plan): string => __('fees.calendar.add_plan', ['plan' => $plan]);

    $screen = Livewire::test(Calendar::class)
        ->assertSee($add('quarterly'))
        ->assertDontSee([$add('monthly'), $add('half-yearly'), $add('annual')]);

    // Mounted by the accountant, then sent by the principal: refused, nothing written.
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::signedIn($school, $principal);
    $screen->call('askAddPlan', 'quarterly')->assertForbidden();
    ActsInSchool::signedIn($school, $accountant);
    $screen = Livewire::test(Calendar::class)->call('askAddPlan', 'quarterly')->assertSee(__('fees.calendar.add_plan_confirm', ['plan' => 'quarterly']));
    ActsInSchool::signedIn($school, $principal);
    $screen->call('addPlan')->assertForbidden();
    expect(FeePlanInstalment::query()->count())->toBe(15);

    // Confirmed by the accountant: the rows are added and the offer is gone. A confirm sent without the dialog does
    // nothing; a plan that is not one is not found.
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(Calendar::class)->call('addPlan')->assertOk();
    expect(FeePlanInstalment::query()->count())->toBe(15);
    Livewire::test(Calendar::class)->call('askAddPlan', 'weekly')->assertNotFound();
    Livewire::test(Calendar::class)->call('askAddPlan', 'quarterly')->call('addPlan')
        ->assertSee(__('fees.calendar.plan_added', ['plan' => 'quarterly']))
        ->assertSee(['March 2026 to May 2026', 'December 2026 to February 2027'])
        ->assertDontSee($add('quarterly'));
    expect(FeePlanInstalment::query()->where('academic_year_id', $year->id)->count())->toBe(19);
});

it('lets the second quarter, June to August, be issued on 1 April: an instalment may be issued before the months it covers', function (): void {
    // 1 April: the day the moved row is issued.
    Carbon::setTestNow('2026-04-01 10:00:00');
    ['year' => $year, 'section' => $section] = FeeDues::school();
    $second = FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', FeePlan::Quarterly)->where('seq', 2)->sole();
    app(SaveInstalment::class)->handle($second, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-04-10'));

    $pema = FeeEnrolments::enrol($section);
    app(SetFeePlan::class)->handle($pema, FeePlan::Quarterly, CarbonImmutable::parse('2026-03-01'));
    FeeDues::generate($pema, '2026-04-01');

    // The first quarter made late, today (its own day was 1 March); the second on its own day, 1 April, due the 10th,
    // though its months start in June; the third not yet.
    $tuition = array_values(array_filter(FeeDues::rows($pema), fn (array $row): bool => $row[0] === 'TUI'));
    expect(array_map(fn (array $row): array => [$row[1], $row[4]], $tuition))->toBe([
        ['2026-03-01..2026-05-31', '2026-04-01'],
        ['2026-06-01..2026-08-31', '2026-04-01'],
    ])
        ->and($tuition[1][5])->toBe('2026-04-10')
        ->and(array_values(apcRows($year, FeePlan::Quarterly))[1])->toBe('quarterly 2: 2026-06-01..2026-08-31 issued 2026-04-01 due 2026-04-10');
});

it('shows the "plan not in the calendar" refusal under the student on the payment form screen, and records nothing (pilot browser test, not tested there)', function (): void {
    ['section' => $section] = apcOldYear();
    SchoolSetting::query()->create(['key' => 'fees.default_plan', 'value' => 'quarterly']);
    app(Settings::class)->forget();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $message = __('fees.enrolment.plan_not_in_calendar', ['year' => '2026', 'plan' => 'quarterly']);

    $screen = Livewire::test(Record::class)->call('choose', $karma->student_id)
        ->set('method', 'mbob')->set('depositAccount', FeePayments::account())->set('bankRef', 'MB-APC-9')->set('amount', '1000')
        ->call('save');
    $screen->assertHasErrors("split.{$karma->student_id}");
    $screen->assertSee($message);
    expect(FeePayment::query()->whereHas('lines', fn ($lines) => $lines->where('student_id', $karma->student_id))->exists())->toBeFalse();
});
