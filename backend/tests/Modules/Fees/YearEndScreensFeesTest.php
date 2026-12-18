<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\SettleAwayMonths;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\Jobs\GenerateDuesJob;
use App\Modules\Fees\Livewire\NeedsAttention;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Queries\NeedsAttention as Worklist;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\People\Livewire\Students\Enrol;
use App\Modules\People\Livewire\Students\MarkLeft;
use App\Modules\People\Livewire\Students\Readmit;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeDues;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * The year-end screens (Task 23) reach the fees leaver features end to end (C11, C12): a student marked as left on
 * the People screen is settled from Fees' Needs attention, a student re-admitted on it has their months away settled
 * and is billed again, and an existing student enrolled on it is billed by the next dues run. No Fees code is called
 * for the People side: only the screens.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** Runs $screen as the school admin (the People screens are theirs), then signs $back in again. */
function yeAsAdmin(School $school, User $back, Closure $screen): void
{
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
    try {
        $screen();
    } finally {
        ActsInSchool::signedIn($school, $back);
    }
}

/** The one tuition charge of $enrolment covering $month. */
function yeTuition(Enrolment $enrolment, string $month): FeeCharge
{
    return FeeCharge::query()->where('enrolment_id', $enrolment->id)->whereDate('covers_from', '<=', $month)->whereDate('covers_to', '>=', $month)->sole();
}

it('puts a leaver marked from the screen on the fees leavers list and settles them', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeeCancellations::school();
    // March to November charged in November, unpaid.
    FeeDues::generate($pema, '2026-11-01');
    $fe = FeeEnrolment::query()->sole();
    $student = Student::query()->findOrFail($pema->student_id);
    expect(Worklist::leavers())->toBe([]);

    // Marked as left on 30 April, on the People screen.
    yeAsAdmin($school, $accountant, fn () => Livewire::test(MarkLeft::class, ['student' => $student])
        ->set('leftOn', '2026-04-30')->call('askLeave')->call('save')->assertHasNoErrors());

    // On the accountant's leavers list, and settled from it: May to November cancelled, March and April still owed.
    expect(Worklist::leavers())->toBe([$fe->id]);
    $page = Livewire::test(NeedsAttention\Leavers::class)->assertSee('Pema');
    $page->call('runRowAction', 'settle', $fe->id, 'Left at the end of April')
        ->assertSee(trans_choice('fees.attention.settled', 7, ['count' => 7]))->assertHasNoErrors();

    expect(Worklist::leavers())->toBe([])
        ->and(Outstanding::ofCharge(yeTuition($pema, '2026-04-01'))->format())->toBe('Nu. 14,000.00')
        ->and(Outstanding::ofCharge(yeTuition($pema, '2026-05-01'))->format())->toBe('Nu. 0.00')
        ->and(AuditEvent::query()->where('action', SettleLeaver::AUDIT)->count())->toBe(1);
});

it('puts a re-admitted student up for away months and bills them again', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeeCancellations::school();
    // March and April charged; she leaves at the end of April, and nothing more is charged while she is away.
    FeeDues::generate($pema, '2026-04-01');
    $student = Student::query()->findOrFail($pema->student_id);
    $section = Enrolment::query()->with('placements')->findOrFail($pema->id)->placements->sole()->section_id;
    yeAsAdmin($school, $accountant, fn () => Livewire::test(MarkLeft::class, ['student' => $student])
        ->set('leftOn', '2026-04-30')->call('askLeave')->call('save')->assertHasNoErrors());
    FeeDues::generate($pema, '2026-11-01');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->count())->toBe(2);

    // Re-admitted on 3 August from the People screen, never settled.
    yeAsAdmin($school, $accountant, fn () => Livewire::test(Readmit::class, ['student' => $student])
        ->set('section', $section)->set('returnOn', '2026-08-03')->call('save')->assertHasNoErrors());

    // Billed again: the next run charges May to November.
    FeeDues::generate($pema, '2026-11-01');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->count())->toBe(9);

    // May to July are the months away: listed, and settled from the Away tab.
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    expect(array_keys(Worklist::away()))->toBe([$fe->id]);
    Livewire::test(NeedsAttention\Away::class)->assertSee('Pema Dorji')
        ->call('runRowAction', 'settle_away', $fe->id, 'Away from May to July')
        ->assertSee(trans_choice('fees.attention.away_settled', 3, ['count' => 3]))->assertHasNoErrors();

    foreach (['2026-05-01', '2026-06-01', '2026-07-01'] as $month) {
        expect(Outstanding::ofCharge(yeTuition($pema, $month))->format())->toBe('Nu. 0.00');
    }
    foreach (['2026-08-01', '2026-11-01'] as $month) {
        expect(Outstanding::ofCharge(yeTuition($pema, $month))->format())->toBe('Nu. 14,000.00');
    }
    expect(Worklist::away())->toBe([])
        ->and(AuditEvent::query()->where('action', SettleAwayMonths::AUDIT)->count())->toBe(1);
});

it('gives an existing student enrolled from the screen a fee enrolment and dues', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeeCancellations::school();
    $section = Enrolment::query()->with('placements')->findOrFail($pema->id)->placements->sole()->section_id;
    // Dawa, an existing student with no enrolment, is enrolled on the screen from 15 November (Pema was enrolled by the setup).
    $dawa = Student::factory()->create(['first_name' => 'Dawa', 'last_name' => 'Lhamo']);
    yeAsAdmin($school, $accountant, fn () => Livewire::test(Enrol::class, ['student' => $dawa])
        ->assertSet('joinedOn', '2026-11-15')->set('section', $section)->call('save')->assertHasNoErrors());
    $enrolment = Enrolment::query()->where('student_id', $dawa->id)->sole();
    expect(FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->exists())->toBeFalse();

    // The next night's run, at 02:00 in Thimphu: a fee enrolment and November's dues, as for Pema, admitted before.
    Carbon::setTestNow('2026-11-15 20:00:00');
    GenerateDuesJob::dispatchSync();

    expect(FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->exists())->toBeTrue()
        ->and(FeeDues::rows($enrolment))->toBe([['TUI', '2026-11-01..2026-11-30', 1, 'Nu. 14,000.00', '2026-11-16', '2026-11-26']])
        ->and(FeeEnrolment::query()->where('enrolment_id', $pema->id)->exists())->toBeTrue();
});

it('names the coming year and what to do when Fees keeps a closed coming-year enrolment from a re-admission (F5-M1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeeCancellations::school();
    // Enrolled for 2027 already, with a charge on it (as EnrolmentGateTest builds one).
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15', 'status' => AcademicYearStatus::Upcoming]);
    $upcoming = Enrolment::factory()->create(['student_id' => $pema->student_id, 'academic_year_id' => $next->id, 'class_id' => $pema->class_id, 'joined_on' => '2027-03-01']);
    FeeEnrolment::factory()->create(['enrolment_id' => $upcoming->id, 'billing_from' => '2027-03-01', 'billing_to' => '2028-02-29']);
    FeeCharge::factory()->create(['enrolment_id' => $upcoming->id, 'student_id' => $pema->student_id]);
    ChecksBooksAfterEach::leaveUnchecked('the coming-year charge is a factory row with no journal: only the refusal is under test');
    $student = Student::query()->findOrFail($pema->student_id);
    $section = Enrolment::query()->with('placements')->findOrFail($pema->id)->placements->sole()->section_id;

    yeAsAdmin($school, $accountant, function () use ($student, $section): void {
        // Fees refuses the void, so the leave closes the 2027 enrolment instead (O13).
        $leave = Livewire::test(MarkLeft::class, ['student' => $student])->set('leftOn', '2026-10-31');
        $leave->set('upcomingEnrolment', 'void')->call('askLeave')->call('save')->assertSee(__('fees.enrolment.has_money'))->assertHasErrors(['upcomingEnrolment']);
        $leave->set('upcomingEnrolment', 'close')->call('askLeave')->call('save')->assertHasNoErrors();

        // Re-admitting voids that enrolment, which Fees refuses: the page says which year, why, and what to do,
        // above the form (the form is about this year's section), not as a bare line about "this enrolment".
        $readmit = Livewire::test(Readmit::class, ['student' => $student])->set('section', $section)->set('returnOn', '2026-11-10')->call('save');
        $readmit->assertSee(__('people.readmit.coming_year_kept', ['years' => '2027', 'reason' => __('fees.enrolment.has_money')]))
            ->assertHasErrors(['formError']);
        $readmit->assertHasNoErrors(['section', 'returnOn']);
    });

    expect(Student::query()->findOrFail($student->id)->status)->toBe(StudentStatus::Left)
        ->and(Enrolment::query()->findOrFail($upcoming->id)->left_on?->toDateString())->toBe('2027-03-01');
});
