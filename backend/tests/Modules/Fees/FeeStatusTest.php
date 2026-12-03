<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Calculation\ChargeStatus;
use App\Modules\Fees\ChargeState;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeeStatusLevel;
use App\Modules\Fees\Livewire\FeeStatus as FeeStatusScreen;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\FeeStatus;
use App\Modules\Fees\Queries\FeeStatusFilter;
use App\Modules\Fees\Queries\FeeStatusRow;
use App\Modules\Fees\Reports\FeeStatusReport;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * Class V of the 2026 year with three students: Pema (V-A) charged March to June, Nu. 20,000 paid on 12 March (March,
 * and Nu. 6,000 of April from advance); Karma (V-A) charged March to November and paid Nu. 130,000 (Nu. 4,000 in
 * advance, Nu. 1,000 of it refunded and Nu. 1,000 more asked back); Dawa (V-B) charged March to November, nothing paid.
 *
 * @return array{school: School, year: AcademicYear, five: SchoolClass, a: Section, b: Section, pema: string, karma: string, dawa: string}
 */
function fsSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'section' => $a, 'pema' => $pema] = FeePayments::school();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $year = AcademicYear::query()->findOrFail($a->academic_year_id);
    $five = SchoolClass::query()->findOrFail($a->class_id);
    $b = sectionIn($year, $five, 'B');
    FeePayments::record([[$pema->student_id, 20_000]]);
    FeeDues::generate($pema, '2026-06-01');

    $karma = FeeEnrolments::enrol($a, 'Karma');
    FeeDues::generate($karma, '2026-11-01');
    $paid = FeePayments::record([[$karma->student_id, 130_000]], ref: 'MB-2002', on: '2026-11-12');
    $line = $paid->lines()->sole();
    $refund = FeeRefunds::approve($school, FeeRefunds::request($line, 1_000), $principal, $accountant);
    FeeRefunds::markPaid($refund);
    FeeRefunds::request($line->refresh(), 1_000);

    $dawa = FeeEnrolments::enrol($b, 'Dawa');
    FeeDues::generate($dawa, '2026-11-01');

    return ['school' => $school, 'year' => $year, 'five' => $five, 'a' => $a, 'b' => $b,
        'pema' => $pema->student_id, 'karma' => $karma->student_id, 'dawa' => $dawa->student_id];
}

/** @return array<string, string> the row's figures, formatted */
function fsFigures(FeeStatusRow $row): array
{
    return [
        'charged' => $row->charged->format(), 'concessions' => $row->concessions->format(), 'writtenOff' => $row->writtenOff->format(),
        'paid' => $row->paid->format(), 'outstanding' => $row->outstanding->format(), 'overdue' => $row->overdue->format(),
        'advance' => $row->advance->format(), 'usable' => $row->usableAdvance->format(),
    ];
}

it('status totals equal the ledger', function (): void {
    ['year' => $year, 'pema' => $pema, 'karma' => $karma, 'dawa' => $dawa] = fsSchool();
    $table = FeeStatus::table(new FeeStatusFilter($year->id));
    $books = app(PartyBalances::class);
    $receivable = Money::sum($books->balances('fees.receivable', PartyKind::Student));
    $advance = Money::sum($books->balances('fees.advance', PartyKind::Student));

    // The school's outstanding is the books' receivable; its advance what the books hold (refunds paid are out of
    // it), with what the students may still use beside it (the refund asked back is not theirs to use).
    expect($table->level)->toBe(FeeStatusLevel::School)
        ->and($table->total->outstanding->chhetrum)->toBe($receivable->chhetrum)
        ->and($table->total->advance->chhetrum)->toBe($advance->chhetrum)
        ->and(fsFigures($table->total))->toBe([
            'charged' => 'Nu. 308,000.00', 'concessions' => 'Nu. 0.00', 'writtenOff' => 'Nu. 0.00',
            'paid' => 'Nu. 146,000.00', 'outstanding' => 'Nu. 162,000.00', 'overdue' => fsOverdue([$pema, $karma, $dawa])->format(),
            'advance' => 'Nu. 3,000.00', 'usable' => 'Nu. 2,000.00',
        ]);

    // Charged less concessions, write-offs and paid is outstanding, at every level and on every row.
    foreach ([$table, FeeStatus::table(new FeeStatusFilter($year->id, classId: $table->rows[0]->id))] as $level) {
        foreach ([...$level->rows, $level->total] as $row) {
            expect($row->charged->minus($row->concessions)->minus($row->writtenOff)->minus($row->paid)->chhetrum)->toBe($row->outstanding->chhetrum);
        }
    }

    // Each student's row ties to the books too.
    $a = FeeStatus::table(new FeeStatusFilter($year->id, sectionId: Section::query()->where('name', 'A')->sole()->id));
    foreach ($a->rows as $row) {
        expect($row->outstanding->chhetrum)->toBe($books->balance('fees.receivable', PartyKind::Student, $row->id)->chhetrum)
            ->and($row->advance->chhetrum)->toBe($books->balance('fees.advance', PartyKind::Student, $row->id)->chhetrum);
    }
});

/**
 * What ChargeStatus calls overdue on $students' charges, summed: what is owed on each charge it names overdue.
 *
 * @param  list<string>  $students
 */
function fsOverdue(array $students, int $grace = 0): Money
{
    $today = CarbonImmutable::now();
    $overdue = Money::zero();
    foreach (FeeCharge::query()->whereIn('student_id', $students)->get() as $charge) {
        $facts = ChargeFactsReader::facts($charge);
        if (ChargeStatus::of($facts, $today, $grace) === ChargeState::Overdue) {
            $overdue = $overdue->plus($charge->amount->minus(Money::sum(array_map(fn ($a): Money => $a->amount, $facts->adjustments)))->minus(Money::sum(array_map(fn ($a): Money => $a->amount, $facts->allocations))));
        }
    }

    return $overdue;
}

it('overdue respects the grace days', function (): void {
    ['school' => $school, 'year' => $year, 'pema' => $pema] = fsSchool();
    $filter = new FeeStatusFilter($year->id);
    $dawa = FeeEnrolments::enrol(Section::query()->where('name', 'B')->sole(), 'Sonam');
    // Sonam's March tuition only, due on 10 March: read on 12 March.
    FeeDues::generate($dawa, '2026-03-01');
    Carbon::setTestNow('2026-03-12 10:00:00');
    $sonam = fn (): FeeStatusRow => collect(FeeStatus::table(new FeeStatusFilter($year->id, sectionId: $dawa->placements()->sole()->section_id))->rows)->firstWhere('id', $dawa->student_id) ?? throw new LogicException('Sonam is not listed.');

    // No grace days (D4): two days past the due day, it is overdue.
    expect(fsFigures($sonam())['overdue'])->toBe('Nu. 14,000.00');

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant, 'grace@example.test'));
    app(SaveSetting::class)->handle('fees.grace_days', 2);
    expect(fsFigures($sonam())['overdue'])->toBe('Nu. 0.00')
        ->and(fsFigures($sonam())['outstanding'])->toBe('Nu. 14,000.00');

    app(SaveSetting::class)->handle('fees.grace_days', 1);
    expect(fsFigures($sonam())['overdue'])->toBe('Nu. 14,000.00');

    // The school's overdue is what ChargeStatus names overdue, with the grace days it is given.
    Carbon::setTestNow('2026-11-15 10:00:00');
    app(SaveSetting::class)->handle('fees.grace_days', 7);
    expect(FeeStatus::table($filter)->total->overdue->chhetrum)->toBe(fsOverdue(array_values(FeeCharge::query()->get()->map(fn (FeeCharge $charge): string => $charge->student_id)->unique()->all()), 7)->chhetrum)
        ->and($pema)->not->toBe('');
});

it('filters by status and plan, and keeps the student list to the section', function (): void {
    ['year' => $year, 'a' => $a, 'b' => $b, 'pema' => $pema, 'karma' => $karma, 'dawa' => $dawa] = fsSchool();
    $ids = fn (FeeStatusFilter $filter): array => array_map(fn (FeeStatusRow $row): string => $row->id, FeeStatus::table($filter)->rows);

    expect($ids(new FeeStatusFilter($year->id, sectionId: $a->id)))->toEqualCanonicalizing([$pema, $karma])
        ->and($ids(new FeeStatusFilter($year->id, sectionId: $a->id, status: 'overdue')))->toBe([$pema])
        ->and($ids(new FeeStatusFilter($year->id, sectionId: $a->id, status: 'nothing_owed')))->toBe([$karma])
        ->and($ids(new FeeStatusFilter($year->id, sectionId: $b->id, status: 'due')))->toBe([])
        ->and(FeeStatus::table(new FeeStatusFilter($year->id, status: 'nothing_owed'))->total->outstanding->format())->toBe('Nu. 0.00');

    // Pema moves to the annual plan from December: on today's month she is still monthly.
    app(SetFeePlan::class)->handle(Enrolment::query()->where('student_id', $pema)->sole(), FeePlan::Annual, CarbonImmutable::parse('2026-12-01'));
    expect($ids(new FeeStatusFilter($year->id, sectionId: $a->id, plan: 'monthly')))->toEqualCanonicalizing([$pema, $karma])
        ->and($ids(new FeeStatusFilter($year->id, sectionId: $a->id, plan: 'annual')))->toBe([]);
    Carbon::setTestNow('2026-12-02 10:00:00');
    expect($ids(new FeeStatusFilter($year->id, sectionId: $a->id, plan: 'annual')))->toBe([$pema]);
});

it('reads each level in one grouped statement, however many students', function (): void {
    ['year' => $year, 'five' => $five, 'a' => $a] = fsSchool();
    $count = function (FeeStatusFilter $filter): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        FeeStatus::table($filter);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $filters = [new FeeStatusFilter($year->id), new FeeStatusFilter($year->id, classId: $five->id), new FeeStatusFilter($year->id, sectionId: $a->id)];
    $before = array_map($count, $filters);
    foreach (['Tashi', 'Kinley', 'Yeshi'] as $name) {
        FeeDues::generate(FeeEnrolments::enrol($a, $name), '2026-05-01');
    }

    expect(array_map($count, $filters))->toBe($before)
        // The level's one statement, the settings and the filter's rows; the whole school's reconciliation adds its four.
        ->and($before[1])->toBeLessThanOrEqual(3)
        ->and($before[2])->toBeLessThanOrEqual(3)
        ->and($before[0])->toBeLessThanOrEqual(10);
});

it('a facilitator cannot open fee status', function (): void {
    ['school' => $school] = fsSchool();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::none();

    http()->actingAs($facilitator, 'web')->get("/s/{$school->slug}/fees/status")->assertForbidden();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/status")->assertOk()->assertSee(__('fees.status.title'));

    ActsInSchool::signedIn($school, $facilitator);
    Livewire::test(FeeStatusScreen::class)->assertForbidden();
});

it('support sees fee status read-only', function (): void {
    ['school' => $school, 'five' => $five] = fsSchool();
    ActsInSchool::none();
    ActsInSchool::asSupport($school);

    Livewire::test(FeeStatusScreen::class)->assertOk()
        ->assertSee('Nu. 162,000.00')->assertSee($five->name)
        // Export reads; nothing on the screen writes.
        ->assertSee(__('ui.export.xlsx'))
        ->assertDontSee(__('fees.nav.record_payment'))
        ->assertDontSeeHtml('wire:click="apply')
        ->call('export', 'xlsx')->assertOk();
});

it('drills from school to class to section to student', function (): void {
    ['school' => $school, 'year' => $year, 'five' => $five, 'a' => $a, 'b' => $b, 'pema' => $pema] = fsSchool();

    $screen = Livewire::test(FeeStatusScreen::class)->assertOk()
        ->assertSee(__('fees.status.level.school'))
        ->assertSee($five->name)->assertSee('Nu. 162,000.00')
        ->call('drill', $five->id)
        ->assertSet('class', $five->id)
        ->assertSee($a->label())->assertSee($b->label())
        ->call('drill', $a->id)
        ->assertSet('section', $a->id)
        ->assertSee('Pema Dorji')->assertSee('Karma Dorji')->assertDontSee('Dawa Dorji')
        // A student's row opens their fees page (their statement is there).
        ->assertSee(route('fees.students.show', ['school' => $school, 'student' => $pema]), false)
        ->call('up')->assertSet('section', '')->assertSee($b->label())
        ->call('up')->assertSet('class', '')->assertSee($five->name);

    // A class or section of another year, or none at all, is not drilled into.
    $screen->call('drill', 'not-an-id')->assertSet('class', '')
        ->set('status', 'overdue')->call('drill', $five->id)->assertSet('class', $five->id)->assertSee('Nu. ')
        ->set('year', $year->id)->assertOk();

    // The export is the level on screen.
    $screen->call('export', 'xlsx')->assertOk();
});

it('reconciles the year\'s figures to the books under the school\'s total (C12 review I4)', function (): void {
    ['school' => $school, 'year' => $year, 'five' => $five, 'pema' => $pema, 'karma' => $karma] = fsSchool();
    // A second year, 2027: Karma is enrolled in it, with nothing charged yet; Pema is not, and pays Nu. 50,000 (her
    // Nu. 36,000 owed and Nu. 14,000 in advance). The 2026 arrears and Pema's advance are other years' and
    // not-enrolled students' then, and the year plus the rest is the books.
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $nextA = sectionIn($next, $five, 'A');
    app(EnrolStudent::class)->handle(Student::query()->findOrFail($karma), $nextA, CarbonImmutable::parse('2027-03-01'));
    FeePayments::record([[$pema, 50_000]], ref: 'MB-3003', on: '2026-11-13');
    $books = app(PartyBalances::class);
    $receivable = Money::sum($books->balances('fees.receivable', PartyKind::Student));
    $advance = Money::sum($books->balances('fees.advance', PartyKind::Student));

    $r = FeeStatus::table(new FeeStatusFilter($next->id))->reconciliation ?? throw new LogicException('No reconciliation.');
    expect($r->yearOutstanding->format())->toBe('Nu. 0.00')
        ->and($r->yearAdvance->format())->toBe('Nu. 3,000.00')
        ->and($r->otherOutstanding->chhetrum)->toBe($receivable->chhetrum)
        ->and($r->yearAdvance->plus($r->otherAdvance)->chhetrum)->toBe($advance->chhetrum)
        ->and($r->otherAdvance->format())->toBe('Nu. 14,000.00')
        ->and($r->booksReceivable->chhetrum)->toBe($receivable->chhetrum)
        ->and($r->ties)->toBeTrue();

    // 2026's own figures, reconciled the same way: Karma's advance is under 2026 too (her enrolment there).
    $r2026 = FeeStatus::table(new FeeStatusFilter($year->id))->reconciliation ?? throw new LogicException('No reconciliation.');
    expect($r2026->yearOutstanding->plus($r2026->otherOutstanding)->chhetrum)->toBe($receivable->chhetrum)
        ->and($r2026->ties)->toBeTrue();

    // A filter (a class, a status) shows the year's rows with no reconciliation; the screen and export say the year.
    expect(FeeStatus::table(new FeeStatusFilter($next->id, status: 'due'))->reconciliation)->toBeNull();
    Livewire::test(FeeStatusScreen::class)->set('year', $next->id)
        ->assertSee(__('fees.status.for_year', ['year' => '2027']))->assertSee(__('fees.status.reconcile.title'))
        ->assertDontSee(__('fees.status.reconcile.differs'));
    expect(app(FeeStatusReport::class)->period(['year' => $next->id]))->toBe(__('fees.status.for_year', ['year' => '2027']))
        ->and(array_map(fn (array $row): mixed => $row['name'] ?? null, iterator_to_array(app(FeeStatusReport::class)->rows(['year' => $next->id]), false)))->toContain(__('fees.status.reconcile.books_receivable'));
    expect($school)->toBeInstanceOf(School::class);
});
