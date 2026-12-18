<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\SendFeeReminders;
use App\Modules\Fees\Documents\ReceiptPdf;
use App\Modules\Fees\Documents\StatementPdf;
use App\Modules\Fees\Livewire\Claims\Index as ClaimsIndex;
use App\Modules\Fees\Livewire\Reminders;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\ChildFees;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\Queries\StudentStatement;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Fees\Support\ReminderDue;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * What to pay by when for a plan discount (pilot plan F2.4; spec 6.1): the fees tab and the statement say "Pay Nu. X
 * by D to get the N% discount." while it can still be earned, X being the net price plus any older dues the
 * allocator settles first. And wherever a charge with a live offer is shown owed (ruling C-10: the fees tab, the
 * statement, the overdue reminder by the app, the parent app's dues, the defaulters list and the ageing by class),
 * "Nu. 7,500.00 less if paid by 31 Mar 2026". Nothing once the offer has lapsed, been earned or ended.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-03-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school with the pilot's schedule from March 2026: tuition Nu. 12,500 a month, the annual plan the default
 * at 5% within 30 days ($payBy null: taken at issue); Pema enrolled from March, her charge not yet made.
 *
 * @return array{school: School, accountant: User, section: Section, pema: Enrolment}
 */
function phSchool(string $switchOver = '2026-03-01', ?int $payBy = 30): array
{
    $fixture = FeeDues::school(switchOver: $switchOver, publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'),
        [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.05'], $payBy === null ? [] : ['annual' => $payBy]);
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');

    return [...$fixture, 'pema' => FeeEnrolments::enrol($fixture['section'])];
}

function phPay(Enrolment $enrolment, int $ngultrum, string $on): void
{
    FeePayments::record([new PaymentLineInput($enrolment->student_id, Money::ngultrum($ngultrum))], on: $on, ref: 'MB-PH-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid7()), -12)));
}

/**
 * The hints of $enrolment's student today, as the screens word them.
 *
 * @return list<string>
 */
function phHints(Enrolment $enrolment): array
{
    return array_map(fn (array $offer): string => PlanDiscountOffers::hint($offer), PlanDiscountOffers::forStudent($enrolment->student_id, app(SchoolClock::class)->today()));
}

/**
 * The statement PDF's data for $enrolment's student.
 *
 * @return array<string, mixed>
 */
function phStatement(Enrolment $enrolment): array
{
    return app(StatementPdf::class)->contents(StudentStatement::for(Student::query()->findOrFail($enrolment->student_id), null, null));
}

it('says "Pay Nu. 1,42,500 by 31 March to get the 5% discount." on the fees tab and the statement while it can still be earned', function (): void {
    ['pema' => $pema] = phSchool();
    FeeDues::generate($pema, '2026-03-01');
    $hint = 'Pay Nu. 142,500.00 by 31 Mar 2026 to get the 5% discount.';

    $offers = PlanDiscountOffers::forStudent($pema->student_id, CarbonImmutable::parse('2026-03-15'));
    expect(array_map(fn (array $offer): array => [$offer['pay']->format(), $offer['by']->toDateString(), $offer['percent']], $offers))->toBe([['Nu. 142,500.00', '2026-03-31', '5']])
        ->and(phHints($pema))->toBe([$hint]);

    // The fees tab: the hint above the charges, and the charge's offer beside what it owes (C-10).
    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($pema->student_id)])->assertOk()
        ->assertSeeInOrder([$hint, __('fees.student.charges'), 'Nu. 150,000.00', 'Nu. 7,500.00 less if paid by 31 Mar 2026']);

    // The statement: under the totals, once.
    $statement = phStatement($pema);
    expect($statement['hints'])->toBe([$hint])
        ->and($statement['offers'])->toBe([FeeCharge::query()->sole()->description.': Nu. 7,500.00 less if paid by 31 Mar 2026']);
    $html = app(PdfRenderer::class)->html(StatementPdf::VIEW, $statement);
    expect(substr_count($html, $hint))->toBe(1)
        ->and(strpos($html, $hint))->toBeGreaterThan((int) strpos($html, __('fees.statement.difference')));

    // On its last day still.
    Carbon::setTestNow('2026-03-31 10:00:00');
    expect(phHints($pema))->toBe([$hint]);
});

it('says Nu. 1,35,000 for a second child, and Nu. 1,30,000 once the November Nu. 12,500 is applied', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'section' => $section] = phSchool('2026-01-01');
    // The second child: a 5% Sibling concession on the full fee, written with the charge (spec 6.2).
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeConcessions::approve($school, FeeConcessions::propose($karma, '0.05', type: 'Sibling'), $principal, $accountant);
    FeeDues::generate($karma, '2026-03-01');
    expect(phHints($karma))->toBe(['Pay Nu. 135,000.00 by 31 Mar 2026 to get the 5% discount.']);

    // The confirmation fee received before the year (R163: 10 February in these books), applied when the charge is made.
    phPay($pema, 12_500, '2026-02-10');
    FeeDues::generate($pema, '2026-03-01');
    expect(phHints($pema))->toBe(['Pay Nu. 130,000.00 by 31 Mar 2026 to get the 5% discount.']);
});

it('adds older dues: with Nu. 5,000 of last month\'s transport still owed it says "Pay Nu. 1,47,500 by 31 March"', function (): void {
    ['pema' => $pema] = phSchool();
    app(RecordOpeningArrears::class)->handle($pema->student_id, $pema->id, Money::ngultrum(5_000), CarbonImmutable::parse('2026-02-20'), 'Transport for February');
    FeeDues::generate($pema, '2026-03-01');

    expect(phHints($pema))->toBe(['Pay Nu. 147,500.00 by 31 Mar 2026 to get the 5% discount.']);
    // Paid, the older dues first: Nu. 1,47,500 earns the discount and settles both.
    phPay($pema, 147_500, '2026-03-14');
    expect(phHints($pema))->toBe([])
        ->and(Money::sum(array_map(fn (FeeCharge $charge): Money => Outstanding::ofCharge($charge), FeeCharge::query()->get()->all()))->format())->toBe('Nu. 0.00');
});

it('says nothing on 1 April, once the discount is given, after a cancellation, and in a school whose discount is taken at issue', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'section' => $section] = phSchool();
    FeeDues::generate($pema, '2026-03-01');

    // Given: nothing more to say.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    phPay($karma, 142_500, '2026-03-14');
    expect(phHints($karma))->toBe([])
        ->and(PlanDiscountOffers::live([$karma->student_id], CarbonImmutable::parse('2026-03-15')))->toBe([]);

    // A cancellation (of the months from June) ends the offer (R31).
    $dawa = FeeEnrolments::enrol($section, 'Dawa');
    FeeDues::generate($dawa, '2026-03-01');
    $charge = FeeCharge::query()->where('enrolment_id', $dawa->id)->sole();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    // Nothing paid on it, so the cancellation needs nobody's approval (design 6.3); one asked for is approved.
    $cancelled = app(CancelCharge::class)->handle($charge, null, CarbonImmutable::parse('2026-06-01'), 'Leaving in May');
    if ($cancelled instanceof FeeAdjustmentRequest) {
        FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(ApproveAdjustmentRequest::class)->handle($cancelled));
    }
    expect(phHints($dawa))->toBe([]);

    // On 1 April the offer has lapsed: the charge is owed at full price, and nothing is offered.
    expect(phHints($pema))->not->toBe([]);
    Carbon::setTestNow('2026-04-01 10:00:00');
    expect(phHints($pema))->toBe([])
        ->and(phStatement($pema)['hints'])->toBe([])
        ->and(phStatement($pema)['offers'])->toBe([]);
    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($pema->student_id)])->assertOk()
        ->assertDontSee('to get the 5% discount')->assertDontSee('less if paid by');
});

it('says nothing in a school whose discount is taken at issue', function (): void {
    ['pema' => $pema] = phSchool(payBy: null);
    FeeDues::generate($pema, '2026-03-01');

    expect(FeeCharge::query()->sole()->amount->format())->toBe('Nu. 142,500.00')
        ->and(phHints($pema))->toBe([])
        ->and(PlanDiscountOffers::live(null, CarbonImmutable::parse('2026-03-15')))->toBe([]);
});

it('shows the offer wherever the charge is shown overdue: the defaulters list, the ageing by class, the reminder by the app and the parent app (C-10)', function (): void {
    ['pema' => $pema] = phSchool();
    FeeDues::generate($pema, '2026-03-01');
    // Due on the 10th, so overdue on the 15th, while the discount can still be earned to the 31st.
    $offer = 'Nu. 7,500.00 less if paid by 31 Mar 2026';
    $registry = app(ReportRegistry::class);
    // A report's row, Money as the screen shows it.
    $row = function (string $key, ?string $name = null) use ($registry): array {
        foreach ($registry->get($key)->rows(FeeReports::resolve($key, [])) as $row) {
            if ($name === null || ($row['name'] ?? null) === $name) {
                return array_map(fn (mixed $cell): mixed => $cell instanceof Money ? $cell->format() : $cell, $row);
            }
        }

        return [];
    };

    $defaulter = $row(FeeReports::DEFAULTERS, 'Pema Dorji');
    expect($defaulter['overdue'] ?? null)->toBe('Nu. 150,000.00')
        ->and($defaulter['discount_offer'] ?? null)->toBe($offer);

    $class = $row(FeeReports::OUTSTANDING_BY_CLASS);
    expect($class['name'] ?? null)->toBe('V')
        ->and($class['discount_offer'] ?? null)->toBe($offer);

    $notice = app(SendFeeReminders::class)->notice(new ReminderDue($pema->student_id, 1, Money::ngultrum(150_000), CarbonImmutable::parse('2026-03-10')), 'Pema', CarbonImmutable::parse('2026-03-15'));
    expect($notice->body)->toContain('Nu. 150,000.00')->toContain($offer);

    $due = ChildFees::dues(Student::query()->findOrFail($pema->student_id), CarbonImmutable::parse('2026-03-15'))[0];
    expect($due['status'])->toBe('overdue')
        ->and(array_map(fn (mixed $part): mixed => $part instanceof Money ? $part->format() : ($part instanceof CarbonImmutable ? $part->toDateString() : $part), $due['discount'] ?? []))
        ->toBe(['amount' => 'Nu. 7,500.00', 'by' => '2026-03-31', 'text' => $offer]);

    // Lapsed: none of them says it.
    Carbon::setTestNow('2026-04-01 10:00:00');
    expect($row(FeeReports::DEFAULTERS, 'Pema Dorji'))->toHaveKey('discount_offer', null)
        ->and($row(FeeReports::OUTSTANDING_BY_CLASS))->toHaveKey('discount_offer', null)
        ->and(app(SendFeeReminders::class)->notice(new ReminderDue($pema->student_id, 1, Money::ngultrum(150_000), CarbonImmutable::parse('2026-03-10')), 'Pema', CarbonImmutable::parse('2026-04-01'))->body)->not->toContain('less if paid by')
        ->and(ChildFees::dues(Student::query()->findOrFail($pema->student_id), CarbonImmutable::parse('2026-04-01'))[0]['discount'])->toBeNull();
});

it('shows the offer for a family whose concession is larger than the discount, on every reader (final review B, I2)', function (string $rate, string $type, int $paid, string $owes, string $pay): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = phSchool();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    FeeConcessions::approve($school, FeeConcessions::propose($pema, $rate, type: $type), $principal, $accountant);
    FeeDues::generate($pema, '2026-03-01');
    if ($paid > 0) {
        phPay($pema, $paid, '2026-03-12');
    }
    $student = Student::query()->findOrFail($pema->student_id);
    $today = CarbonImmutable::parse('2026-03-15');
    $offer = 'Nu. 7,500.00 less if paid by 31 Mar 2026';
    $row = function (string $key) use ($student): array {
        foreach (app(ReportRegistry::class)->get($key)->rows(FeeReports::resolve($key, [])) as $row) {
            if ($key !== FeeReports::DEFAULTERS || ($row['name'] ?? null) === $student->first_name.' '.$student->last_name) {
                return $row;
            }
        }

        return [];
    };

    expect(Outstanding::ofCharge(FeeCharge::query()->sole())->format())->toBe($owes)
        ->and(phHints($pema))->toBe(["Pay {$pay} by 31 Mar 2026 to get the 5% discount."])
        ->and(PlanDiscountOffers::byStudent([$student->id], $today))->toBe([$student->id => $offer])
        ->and(phStatement($pema)['offers'])->toBe([FeeCharge::query()->sole()->description.': '.$offer])
        ->and($row(FeeReports::DEFAULTERS)['discount_offer'] ?? null)->toBe($offer)
        ->and($row(FeeReports::OUTSTANDING_BY_CLASS)['discount_offer'] ?? null)->toBe($offer)
        ->and(app(SendFeeReminders::class)->notice(new ReminderDue($student->id, 1, Money::ngultrum(1), CarbonImmutable::parse('2026-03-10')), 'Pema', $today)->body)->toContain($offer)
        ->and(ChildFees::dues($student, $today)[0]['discount']['text'] ?? null)->toBe($offer);
    Livewire::test(StudentFees::class, ['student' => $student])->assertOk()->assertSee($offer);

    // Paying what the hint says settles the charge with the discount.
    phPay($pema, (int) str_replace([',', 'Nu. ', '.00'], '', $pay), '2026-03-15');
    expect(Outstanding::ofCharge(FeeCharge::query()->sole())->format())->toBe('Nu. 0.00')
        ->and(PlanDiscountOffers::byStudent([$student->id], $today))->toBe([]);
})->with([
    'a third child (10% sibling), Nu. 1,22,000 paid' => ['0.10', 'Sibling', 122_000, 'Nu. 13,000.00', 'Nu. 5,500.00'],
    'a 50% scholarship, nothing paid' => ['0.50', 'Scholarship', 0, 'Nu. 75,000.00', 'Nu. 67,500.00'],
]);

it('shows beside a claim paid in time what money paid that day settles, not the full price (final review B, M9)', function (): void {
    ['pema' => $pema] = phSchool();
    FeeDues::generate($pema, '2026-03-01');
    $student = Student::query()->findOrFail($pema->student_id);
    FeePaymentClaim::factory()->create(['student_id' => $student->id, 'sent_by_guardian_id' => Guardian::factory()->create(['name' => 'Deki Dorji'])->id,
        'amount' => Money::ngultrum(100_000), 'paid_on' => '2026-03-14']);

    Livewire::test(ClaimsIndex::class)->assertSee('Nu. 142,500.00')->assertDontSee('Nu. 150,000.00');

    // Paid after the offer's last day: the full price.
    FeePaymentClaim::query()->update(['paid_on' => '2026-04-02']);
    Carbon::setTestNow('2026-04-03 10:00:00');
    Livewire::test(ClaimsIndex::class)->assertSee('Nu. 150,000.00');
});

it('says the offer on the receipt beside what is still owed, and on the reminders preview beside the overdue amount (final review B, M11; review C, B3)', function (): void {
    ['pema' => $pema] = phSchool();
    FeeDues::generate($pema, '2026-03-01');
    $offer = 'Nu. 7,500.00 less if paid by 31 Mar 2026';
    $guardian = Guardian::factory()->create(['name' => 'Deki Lhamo', 'phone' => '+97517000001']);
    GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $pema->student_id, 'is_primary' => true]);
    SchoolSetting::factory()->create(['key' => 'fees.reminders.enabled', 'value' => true]);

    // Overdue since 10 March: the preview of 13 March says the offer beside Nu. 1,50,000.
    Carbon::setTestNow('2026-03-13 10:00:00');
    Livewire::test(Reminders::class)->assertOk()->assertSeeText('Nu. 150,000.00 · '.$offer);

    // Nu. 1,00,000 paid on the 15th: the receipt says Nu. 50,000 still owed, and Nu. 42,500 by the 31st settles it.
    Carbon::setTestNow('2026-03-15 10:00:00');
    $payment = FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(100_000))], on: '2026-03-15', ref: 'MB-PH-RCT1');
    $student = app(ReceiptPdf::class)->contents($payment)['students'][0];
    expect([$student['stillOwed'], $student['offer']])->toBe(['Nu. 50,000.00', $offer]);

    // Once lapsed, no offer.
    Carbon::setTestNow('2026-04-01 10:00:00');
    expect(app(ReceiptPdf::class)->contents($payment)['students'][0]['offer'])->toBeNull();
});
