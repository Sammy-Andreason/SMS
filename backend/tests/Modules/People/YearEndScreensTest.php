<?php

declare(strict_types=1);

use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\PromoteYear;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Livewire\Students\Enrol as EnrolScreen;
use App\Modules\People\Livewire\Students\Index as StudentIndex;
use App\Modules\People\Livewire\Students\MarkLeft as MarkLeftScreen;
use App\Modules\People\Livewire\Students\Promote as PromoteScreen;
use App\Modules\People\Livewire\Students\Readmit as ReadmitScreen;
use App\Modules\People\Livewire\Students\Show as StudentShow;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Table\TableView;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\ScreenPermissions;

/*
 * The year-end screens (Task 23): mark a student as left (SaveStudent, O7, O13), enrol an existing student in a year
 * (EnrolStudent, O24) and re-admit a leaver (ReadmitStudent, O14), reached from the student record, the list and the
 * promotion screen. The Actions' rules are the screens' rules: these tests check that each screen calls its Action
 * and shows its refusals under the fields, not the rules again.
 */

// The clock is held on 14 November 2026, noon in Thimphu, so the dates below keep their meaning.
beforeEach(function (): void {
    http()->travelTo(CarbonImmutable::parse('2026-11-14 12:00:00', 'Asia/Thimphu'));
});

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * In $school: a closed 2025, a current 2026 (V-A, V-B, VI-A) and an upcoming 2027 (V-A, VI-A).
 *
 * @return array{old: AcademicYear, year: AcademicYear, next: AcademicYear, five: SchoolClass, six: SchoolClass, va: Section, vb: Section, via: Section, nextVa: Section, nextVia: Section}
 */
function yearEndSetup(School $school): array
{
    return inSchool($school, function (): array {
        $old = AcademicYear::factory()->create(['name' => '2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => AcademicYearStatus::Closed]);
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);

        return [
            'old' => $old, 'year' => $year, 'next' => $next, 'five' => $five, 'six' => $six,
            'va' => sectionIn($year, $five, 'A'), 'vb' => sectionIn($year, $five, 'B'), 'via' => sectionIn($year, $six, 'A'),
            'nextVa' => sectionIn($next, $five, 'A'), 'nextVia' => sectionIn($next, $six, 'A'),
        ];
    });
}

/** A student "$first Dorji" enrolled in $section from $on (none when $section is null). */
function yearEndStudent(string $first, ?Section $section = null, string $on = '2026-03-01'): Student
{
    $student = Student::factory()->create(['first_name' => $first, 'last_name' => 'Dorji']);
    if ($section !== null) {
        app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse($on));
    }

    return $student;
}

/** $student's enrolment in $year that is not void. */
function yearEndEnrolment(Student $student, AcademicYear $year): ?Enrolment
{
    return Enrolment::query()->where('student_id', $student->id)->where('academic_year_id', $year->id)->where('status', '!=', EnrolmentStatus::Void)->first();
}

/** @return list<array{string, string, string|null}> the enrolment's placements as [section id, from, until] */
function yearEndPlacements(Enrolment $enrolment): array
{
    return array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get()
        ->map(fn (EnrolmentPlacement $p): array => [$p->section_id, $p->starts_on->toDateString(), $p->ends_on?->toDateString()])->all());
}

/** The paths of the three screens for $student in $school. */
function yearEndPath(School $school, Student $student, string $screen): string
{
    return "/s/{$school->slug}/students/{$student->id}/{$screen}";
}

it('marks a student as left from the record, closing the enrolment and placement on the day', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $pema = inSchool($a, fn (): Student => yearEndStudent('Pema', $s['va']));
    $admin = ActsInSchool::setupAdmin($a);
    ActsInSchool::none();

    // The record offers it to a manager, for an active student.
    http()->actingAs($admin, 'web');
    http()->get("/s/{$a->slug}/students/{$pema->id}")->assertOk()->assertSee(yearEndPath($a, $pema, 'leave'))->assertDontSee(yearEndPath($a, $pema, 'readmit'));

    ActsInSchool::signedIn($a, $admin);
    $screen = Livewire::test(MarkLeftScreen::class, ['student' => $pema])
        ->assertSet('leftOn', '2026-11-14')
        ->assertDontSee(__('people.leave.upcoming_choice'));
    // No coming-year enrolment: nothing to ask about it.
    expect($screen->viewData('upcoming'))->toBe([]);

    // A day that has not come is recorded in advance (the accountant, 2026-12-21): the confirm step says what will
    // happen; a day that has come gets the usual words, today included.
    $ahead = __('people.leave.warning_ahead', ['day' => '20 Nov 2026']);
    $screen->set('leftOn', '2026-11-20')->call('askLeave')->assertSet('asking', 'leave')->assertSee($ahead)->assertDontSee(__('people.leave.warning'))
        ->assertSee(__('people.leave.confirm_ahead', ['name' => 'Pema Dorji', 'day' => '20 Nov 2026']))->assertSee(__('people.leave.submit_ahead'));
    $screen->call('stopAsking')->set('leftOn', '2026-11-14')->call('askLeave')->assertSee(__('people.leave.warning'))->assertDontSee(__('people.leave.warning_ahead', ['day' => '14 Nov 2026']));
    $screen->call('stopAsking');
    expect($ahead)->not->toBe('people.leave.warning_ahead')->and(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Active);

    // A save the confirm dialog did not ask for does nothing.
    $screen->set('leftOn', '2026-10-31')->call('save')->assertNoRedirect();
    expect(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Active);

    // The confirm step names the student, the class and the day.
    $screen->call('askLeave')->assertSet('asking', 'leave')
        ->assertSee(__('people.leave.confirm', ['name' => 'Pema Dorji', 'class' => 'V', 'day' => '31 Oct 2026']))
        ->call('save')
        ->assertRedirect(route('people.students.show', ['school' => $a, 'student' => $pema, 'tab' => 'office']));

    $enrolment = yearEndEnrolment($pema, $s['year']) ?? throw new LogicException('no enrolment');
    expect(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Left)
        ->and([$enrolment->status, $enrolment->left_on?->toDateString()])->toBe([EnrolmentStatus::Left, '2026-10-31'])
        ->and(yearEndPlacements($enrolment))->toBe([[$s['va']->id, '2026-03-01', '2026-10-31']]);

    // The record now shows the leaving day, and offers re-admission instead of leaving or enrolling.
    Livewire::test(StudentShow::class, ['student' => $pema->refresh()])
        ->assertSee(__('people.students.left_on', ['day' => '31 Oct 2026']))
        ->assertDontSee(yearEndPath($a, $pema, 'leave'))
        ->assertDontSee(yearEndPath($a, $pema, 'enrol'))
        ->assertSee(yearEndPath($a, $pema, 'readmit'));

    // The screen for a student who has left says so, and has nothing to save.
    Livewire::test(MarkLeftScreen::class, ['student' => $pema])->assertOk()->assertSee(__('people.leave.already_left'))
        ->call('askLeave')->assertSet('asking', '');
});

it('records a leaving day in advance from the record, shows it while it is to come, and changes or cancels it', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $pema = inSchool($a, fn (): Student => yearEndStudent('Pema', $s['va']));
    $admin = ActsInSchool::setupAdmin($a);
    $record = route('people.students.show', ['school' => $a, 'student' => $pema, 'tab' => 'office']);
    $leavingOn = fn (): ?string => yearEndEnrolment($pema, $s['year'])?->leaving_on?->toDateString();

    // A day after the year's last is refused under the field, in plain words; nothing is kept.
    $refused = Livewire::test(MarkLeftScreen::class, ['student' => $pema])->set('leftOn', '2027-01-05')->call('askLeave')->call('save');
    $refused->assertHasErrors(['leftOn']);
    $refused->assertSee(__('people.student.left_on_after_year'))->assertNoRedirect();
    expect($leavingOn())->toBeNull();

    // 20 November, six days ahead: recorded, and the student stays active in their section.
    Livewire::test(MarkLeftScreen::class, ['student' => $pema])->set('leftOn', '2026-11-20')->call('askLeave')->call('save')->assertRedirect($record);
    expect(session('status'))->toBe(__('people.leave.saved_ahead', ['name' => 'Pema Dorji', 'day' => '20 Nov 2026']))
        ->and(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Active)
        ->and($leavingOn())->toBe('2026-11-20')
        ->and(yearEndPlacements(yearEndEnrolment($pema, $s['year']) ?? throw new LogicException('no enrolment')))->toBe([[$s['va']->id, '2026-03-01', null]]);

    // The record and the list say so, plainly; re-admission is not offered, the leave screen is (to change the day).
    Livewire::test(StudentShow::class, ['student' => $pema->refresh()])
        ->assertSee(__('people.students.status.active'))->assertSee(__('people.students.leaving_on', ['day' => '20 Nov 2026']))
        ->assertSee(__('people.students.leaving_button'))->assertSee(yearEndPath($a, $pema, 'leave'))->assertDontSee(yearEndPath($a, $pema, 'readmit'));
    Livewire::test(StudentIndex::class)->assertSee(__('people.students.status.leaving', ['day' => '20 Nov 2026']))->assertSee('V');
    Livewire::test(ReadmitScreen::class, ['student' => $pema])->assertSee(__('people.readmit.not_left'));

    // The leave screen shows the day, and the form changes it.
    $screen = Livewire::test(MarkLeftScreen::class, ['student' => $pema])
        ->assertSet('leftOn', '2026-11-20')
        ->assertSee(__('people.leave.pending', ['name' => 'Pema Dorji', 'day' => '20 Nov 2026']))
        ->assertSee(__('people.leave.change_submit'))->assertSee(__('people.leave.cancel_button'));
    $screen->set('leftOn', '2026-12-04')->call('askLeave')->call('save')->assertRedirect($record);
    expect($leavingOn())->toBe('2026-12-04');

    // Cancel leaving day: asked first, then the student simply stays.
    $screen = Livewire::test(MarkLeftScreen::class, ['student' => $pema]);
    $screen->call('cancelLeaving')->assertNoRedirect();
    expect($leavingOn())->toBe('2026-12-04');
    $screen->call('askCancel')->assertSet('asking', 'cancel')
        ->assertSee(__('people.leave.cancel_confirm', ['name' => 'Pema Dorji', 'day' => '4 Dec 2026']))->assertSee(__('people.leave.cancel_warning'))
        ->call('cancelLeaving')->assertRedirect($record);
    expect(session('status'))->toBe(__('people.leave.cancelled', ['name' => 'Pema Dorji']))
        ->and($leavingOn())->toBeNull()
        ->and(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Active);
    Livewire::test(StudentShow::class, ['student' => $pema->refresh()])->assertDontSee(__('people.students.leaving_on', ['day' => '4 Dec 2026']))->assertSee(__('people.students.leave_button'));
    // With no day recorded there is nothing to cancel, and the screen does not offer it.
    Livewire::test(MarkLeftScreen::class, ['student' => $pema])->assertDontSee(__('people.leave.cancel_button'))->call('askCancel')->assertSet('asking', '');

    // A user who may not manage students can do none of it.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Facilitator));
    Livewire::test(MarkLeftScreen::class, ['student' => $pema])->assertForbidden();
    ActsInSchool::signedIn($a, $admin);
});

it('writes the settling of a leaving day that has passed as nobody\'s act, whoever enters the school first', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $pema = inSchool($a, fn (): Student => yearEndStudent('Pema', $s['va']));
    ActsInSchool::setupAdmin($a);
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-11-20'], $pema);
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    ActsInSchool::none();

    // 21 November: a facilitator's request is the first to enter the school.
    http()->travelTo(CarbonImmutable::parse('2026-11-21 08:00:00', 'Asia/Thimphu'));
    http()->actingAs($facilitator, 'web')->get("/s/{$a->slug}/students")->assertOk();

    inSchool($a, function () use ($pema, $facilitator): void {
        expect(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Left);
        $events = AuditEvent::query()->where('subject_id', $pema->id)->where('occurred_at', '>=', '2026-11-20 18:00:00')->get();
        expect($events)->not->toBeEmpty()
            ->and($events->pluck('actor_user_id')->unique()->all())->toBe([null])
            ->and($events->pluck('actor_role')->unique()->all())->toBe([null])
            // Nor the address and request of whoever opened the page.
            ->and($events->pluck('ip')->unique()->all())->toBe([null])
            ->and($events->pluck('request_id')->unique()->all())->toBe([null])
            ->and(AuditEvent::query()->where('actor_user_id', $facilitator->id)->count())->toBe(0);
    });
});

it('asks what to do with a coming-year enrolment only when there is one, and does it', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    [$close, $void] = inSchool($a, function () use ($s): array {
        $close = yearEndStudent('Close', $s['va']);
        $void = yearEndStudent('Void', $s['vb']);
        foreach ([$close, $void] as $student) {
            app(EnrolStudent::class)->handle($student, $s['nextVia'], CarbonImmutable::parse('2027-01-01'));
        }

        return [$close, $void];
    });
    ActsInSchool::setupAdmin($a);

    // Asked, because the student is enrolled for 2027; leaving without a choice is refused under it.
    $screen = Livewire::test(MarkLeftScreen::class, ['student' => $close])
        ->assertSee(__('people.leave.upcoming', ['years' => '2027']));
    expect($screen->viewData('upcoming'))->toBe(['2027']);
    $screen->call('askLeave')->call('save')
        ->assertSee(__('people.student.upcoming_enrolment_required'))->assertSet('asking', '')
        ->assertHasErrors(['upcomingEnrolment']);
    expect(Student::query()->findOrFail($close->id)->status)->toBe(StudentStatus::Active);

    // Close: the 2027 enrolment is closed as left on that year's first day (SaveStudent's rule).
    $screen->set('upcomingEnrolment', 'close')->call('askLeave')->call('save')->assertHasNoErrors();
    $next = yearEndEnrolment($close, $s['next']) ?? throw new LogicException('no 2027 enrolment');
    expect([$next->status, $next->left_on?->toDateString()])->toBe([EnrolmentStatus::Left, '2027-01-01'])
        ->and(yearEndEnrolment($close, $s['year'])?->status)->toBe(EnrolmentStatus::Left);
    // The record shows the day they left, not the day the coming-year enrolment was closed on.
    Livewire::test(StudentShow::class, ['student' => $close->refresh()])
        ->assertSee(__('people.students.left_on', ['day' => '14 Nov 2026']))
        ->assertDontSee(__('people.students.left_on', ['day' => '1 Jan 2027']));

    // Void: the 2027 enrolment is voided.
    Livewire::test(MarkLeftScreen::class, ['student' => $void])
        ->set('upcomingEnrolment', 'void')->call('askLeave')->call('save')->assertHasNoErrors();
    expect(Enrolment::query()->where('student_id', $void->id)->where('academic_year_id', $s['next']->id)->value('status'))->toBe(EnrolmentStatus::Void)
        ->and(Student::query()->findOrFail($void->id)->status)->toBe(StudentStatus::Left);
});

it('shows the leaving refusals under their fields, the fees refusal to void among them', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $pema = inSchool($a, function () use ($s): Student {
        $pema = yearEndStudent('Pema', $s['va']);
        app(EnrolStudent::class)->handle($pema, $s['nextVa'], CarbonImmutable::parse('2027-01-01'));

        return $pema;
    });
    ActsInSchool::setupAdmin($a);
    $screen = Livewire::test(MarkLeftScreen::class, ['student' => $pema])->set('upcomingEnrolment', 'close');

    // Before the day the student joined: SaveStudent's refusal, under the day.
    $screen->set('leftOn', '2026-02-01')->call('askLeave')->call('save')
        ->assertSee(__('people.student.left_on_too_early'))->assertSet('asking', '')->assertHasErrors(['leftOn']);
    // A day that is not a date is refused under the field before the confirm step opens (it would name the text).
    $screen->set('leftOn', 'not a day')->call('askLeave')
        ->assertSet('asking', '')->assertSee(__('people.student.left_on_invalid'))->assertHasErrors(['leftOn']);

    // A module that hangs money on the coming-year enrolment refuses its void (Fees' gate): shown under the choice.
    app()->instance(EnrolmentChangeGate::class, new class implements EnrolmentChangeGate
    {
        public function refusalToVoid(Enrolment $enrolment): FieldError
        {
            return new FieldError('enrolment', 'fees.enrolment.has_money');
        }

        public function refusalToMoveJoiningDay(Enrolment $enrolment, CarbonImmutable $to): ?FieldError
        {
            return null;
        }
    });
    $screen->set('leftOn', '2026-10-31')->set('upcomingEnrolment', 'void')->call('askLeave')->call('save')
        ->assertSee(__('fees.enrolment.has_money'))
        // The form stays, as it was: a refused leaving leaves the student as they were, on the page too.
        ->assertDontSee(__('people.leave.already_left'))
        ->assertHasErrors(['upcomingEnrolment']);

    // Nothing was written by any of them.
    expect(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Active)
        ->and(yearEndEnrolment($pema, $s['year'])?->status)->toBe(EnrolmentStatus::Active)
        ->and(yearEndEnrolment($pema, $s['next'])?->status)->toBe(EnrolmentStatus::Active);
});

it('enrols an existing student in the current year and in an upcoming year', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    [$dawa, $voided] = inSchool($a, function () use ($s): array {
        $voided = sectionIn($s['year'], $s['six'], 'Z');
        app(VoidSection::class)->handle($voided);

        return [yearEndStudent('Dawa'), $voided];
    });
    $admin = ActsInSchool::setupAdmin($a);
    ActsInSchool::none();

    http()->actingAs($admin, 'web');
    http()->get("/s/{$a->slug}/students/{$dawa->id}")->assertOk()->assertSee(yearEndPath($a, $dawa, 'enrol'));

    ActsInSchool::signedIn($a, $admin);
    // The current year and the upcoming one (never a closed one); that year's sections that are not void, every class.
    $screen = Livewire::test(EnrolScreen::class, ['student' => $dawa])
        ->assertSet('year', $s['year']->id)->assertSet('joinedOn', '2026-11-14');
    expect(array_keys((array) $screen->viewData('years')))->toBe([$s['year']->id, $s['next']->id])
        ->and($screen->viewData('sections'))->toBe([$s['va']->id => 'V · A', $s['vb']->id => 'V · B', $s['via']->id => 'VI · A']);

    // EnrolStudent's refusals, under their fields.
    $screen->call('save')->assertHasErrors(['section']);
    $screen->set('section', $s['va']->id)->set('joinedOn', '2027-02-01')->call('save')->assertSee(__('people.enrolment.date_outside_year'))->assertHasErrors(['joinedOn']);
    $screen->set('joinedOn', 'soon')->call('save')->assertHasErrors(['joinedOn']);
    expect(Enrolment::query()->where('student_id', $dawa->id)->count())->toBe(0);

    $screen->set('joinedOn', '2026-11-14')->call('save')
        ->assertRedirect(route('people.students.show', ['school' => $a, 'student' => $dawa, 'tab' => 'office']));
    $now = yearEndEnrolment($dawa, $s['year']) ?? throw new LogicException('not enrolled');
    expect([$now->class_id, $now->joined_on->toDateString()])->toBe([$s['five']->id, '2026-11-14'])
        ->and(yearEndPlacements($now))->toBe([[$s['va']->id, '2026-11-14', null]]);

    // Again for the same year: refused under the section.
    Livewire::test(EnrolScreen::class, ['student' => $dawa])->set('year', $s['year']->id)->set('section', $s['vb']->id)->call('save')
        ->assertSee(__('people.enrolment.already_enrolled'))->assertHasErrors(['section']);

    // The upcoming year: chosen first now, the day kept within it, its own sections.
    $next = Livewire::test(EnrolScreen::class, ['student' => $dawa])->assertSet('year', $s['next']->id)->assertSet('joinedOn', '2027-01-01');
    expect($next->viewData('sections'))->toBe([$s['nextVa']->id => 'V · A', $s['nextVia']->id => 'VI · A']);
    $next->set('section', $s['nextVia']->id)->call('save')->assertHasNoErrors();
    expect(yearEndEnrolment($dawa, $s['next'])?->class_id)->toBe($s['six']->id);

    // Changing the year back resets the section and keeps the day within the year chosen.
    $next->set('year', $s['year']->id)->assertSet('section', '')->assertSet('joinedOn', '2026-11-14');
});

it('enrols a held-back student in the same class again', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $repeats = inSchool($a, function () use ($s): Student {
        $repeats = yearEndStudent('Repeats', $s['va']);
        yearEndStudent('Moves', $s['va']);
        // Promoted V-A to VI-A, keeping Repeats back.
        app(PromoteYear::class)->handle($s['year'], $s['next'], [$s['va']->id => $s['nextVia']->id], [$repeats->id], CarbonImmutable::parse('2027-01-01'));

        return $repeats;
    });
    ActsInSchool::setupAdmin($a);

    // Class V is offered in 2027 too, so the student repeats it.
    Livewire::withQueryParams(['year' => $s['next']->id])->test(EnrolScreen::class, ['student' => $repeats])
        ->assertSet('year', $s['next']->id)
        ->set('section', $s['nextVa']->id)->call('save')->assertHasNoErrors();

    expect(yearEndEnrolment($repeats, $s['next'])?->class_id)->toBe($s['five']->id)
        ->and(yearEndEnrolment($repeats, $s['year'])?->class_id)->toBe($s['five']->id);
});

it('offers enrol only when the student has no enrolment in the year that is not void', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    [$both, $left] = inSchool($a, function () use ($s): array {
        $both = yearEndStudent('Both', $s['va']);
        app(EnrolStudent::class)->handle($both, $s['nextVa'], CarbonImmutable::parse('2027-01-01'));
        $left = yearEndStudent('Gone', $s['vb']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-30'], $left);

        return [$both, $left];
    });
    ActsInSchool::setupAdmin($a);

    // Enrolled in both open years: no button.
    Livewire::test(StudentShow::class, ['student' => $both])->assertDontSee(yearEndPath($a, $both, 'enrol'));

    // Once the 2027 enrolment is voided (a mistake, O12), 2027 is free again: offered, and chosen on the screen.
    inSchool($a, fn () => app(VoidEnrolment::class)->handle(yearEndEnrolment($both, $s['next']) ?? throw new LogicException('none')));
    Livewire::test(StudentShow::class, ['student' => $both])->assertSee(yearEndPath($a, $both, 'enrol'));
    Livewire::test(EnrolScreen::class, ['student' => $both])->assertSet('year', $s['next']->id);

    // A student who has left: no button, and the screen says why and leaves the refusal to EnrolStudent.
    Livewire::test(StudentShow::class, ['student' => $left])->assertDontSee(yearEndPath($a, $left, 'enrol'));
    Livewire::test(EnrolScreen::class, ['student' => $left])->assertOk()->assertSee(__('people.enrol.has_left'))
        ->set('year', $s['next']->id)->set('section', $s['nextVa']->id)->call('save')
        ->assertSee(__('people.enrolment.student_left'));
    expect(yearEndEnrolment($left, $s['next']))->toBeNull();
});

it('re-admits a leaver into the same class from a day, as the school admin', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $pema = inSchool($a, function () use ($s): Student {
        $pema = yearEndStudent('Pema', $s['va']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-30'], $pema);

        return $pema;
    });
    $admin = ActsInSchool::setupAdmin($a);
    ActsInSchool::none();

    http()->actingAs($admin, 'web');
    http()->get("/s/{$a->slug}/students/{$pema->id}")->assertOk()->assertSee(yearEndPath($a, $pema, 'readmit'));

    ActsInSchool::signedIn($a, $admin);
    // The enrolment was closed by the leaving: only its own class's sections.
    $screen = Livewire::test(ReadmitScreen::class, ['student' => $pema])->assertSet('returnOn', '2026-11-14');
    expect($screen->viewData('sections'))->toBe([$s['va']->id => 'V · A', $s['vb']->id => 'V · B']);

    // ReadmitStudent's refusals, under their fields; nothing written.
    $screen->call('save')->assertHasErrors(['section']);
    $screen->set('section', $s['via']->id)->call('save')->assertSee(__('people.readmission.other_class'))->assertHasErrors(['section']);
    $screen->set('section', $s['vb']->id)->set('returnOn', '2026-06-15')->call('save')->assertSee(__('people.readmission.too_early'))->assertHasErrors(['returnOn']);
    $screen->set('returnOn', 'later')->call('save')->assertHasErrors(['returnOn']);
    expect(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Left);

    $screen->set('returnOn', '2026-08-03')->call('save')
        ->assertRedirect(route('people.students.show', ['school' => $a, 'student' => $pema, 'tab' => 'office']));

    $enrolment = yearEndEnrolment($pema, $s['year']) ?? throw new LogicException('no enrolment');
    expect(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Active)
        ->and([$enrolment->status, $enrolment->left_on])->toBe([EnrolmentStatus::Active, null])
        ->and(yearEndPlacements($enrolment))->toBe([[$s['va']->id, '2026-03-01', '2026-06-30'], [$s['vb']->id, '2026-08-03', null]]);

    // Back: the record offers leaving again, not re-admission; the screen says the student has not left.
    Livewire::test(StudentShow::class, ['student' => $pema->refresh()])->assertSee(yearEndPath($a, $pema, 'leave'))->assertDontSee(yearEndPath($a, $pema, 'readmit'));
    Livewire::test(ReadmitScreen::class, ['student' => $pema])->assertOk()->assertSee(__('people.readmit.not_left'))
        ->set('section', $s['va']->id)->call('save')->assertSee(__('people.readmission.not_left'));
});

it('re-admits a leaver whose year has no enrolment through a fresh enrolment', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $karma = inSchool($a, fn (): Student => Student::factory()->create(['first_name' => 'Karma', 'last_name' => 'Wangmo', 'status' => StudentStatus::Left]));
    ActsInSchool::setupAdmin($a);

    // Never enrolled, so no leaving day to show.
    Livewire::test(StudentShow::class, ['student' => $karma])->assertSee(__('people.students.status.left'))->assertDontSee('Left on');

    // No enrolment this year: every class's sections of the current year.
    $screen = Livewire::test(ReadmitScreen::class, ['student' => $karma]);
    expect($screen->viewData('sections'))->toBe([$s['va']->id => 'V · A', $s['vb']->id => 'V · B', $s['via']->id => 'VI · A']);
    $screen->set('section', $s['via']->id)->set('returnOn', '2026-09-01')->call('save')->assertHasNoErrors();

    $enrolment = yearEndEnrolment($karma, $s['year']) ?? throw new LogicException('no enrolment');
    expect([$enrolment->class_id, $enrolment->joined_on->toDateString(), $enrolment->status])->toBe([$s['six']->id, '2026-09-01', EnrolmentStatus::Active])
        ->and(Student::query()->findOrFail($karma->id)->status)->toBe(StudentStatus::Active);
});

it('refuses re-admit to a principal and an accountant, and does not render the button', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $pema = inSchool($a, function () use ($s): Student {
        $pema = yearEndStudent('Pema', $s['va']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-30'], $pema);

        return $pema;
    });
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    foreach ([Role::Principal, Role::Accountant] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        ActsInSchool::none();
        http()->actingAs($user, 'web');
        http()->get("/s/{$a->slug}/students/{$pema->id}")->assertOk()->assertDontSee(yearEndPath($a, $pema, 'readmit'));
        http()->get(yearEndPath($a, $pema, 'readmit'))->assertForbidden();

        ActsInSchool::signedIn($a, $user);
        Livewire::test(ReadmitScreen::class, ['student' => $pema])->assertForbidden();

        // Mounted by the school admin, saved by them: refused, and nothing changes.
        ActsInSchool::signedIn($a, $admin);
        $mounted = Livewire::test(ReadmitScreen::class, ['student' => $pema])->set('section', $s['va']->id)->set('returnOn', '2026-08-03');
        ActsInSchool::signedIn($a, $user);
        $mounted->call('save')->assertForbidden();
    }

    // Support manages students but may not re-admit (O14).
    ActsInSchool::asSupport($a);
    Livewire::test(StudentShow::class, ['student' => $pema])->assertDontSee(yearEndPath($a, $pema, 'readmit'));
    Livewire::test(ReadmitScreen::class, ['student' => $pema])->assertForbidden();

    expect(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Left);
});

it('finds a left student and an unenrolled student from the student list', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    inSchool($a, function () use ($s): void {
        yearEndStudent('Stays', $s['va']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-30'], yearEndStudent('Leaver', $s['vb']));
        yearEndStudent('Unenrolled');
        Student::factory()->create(['first_name' => 'Never', 'last_name' => 'Back', 'status' => StudentStatus::Left]);
    });
    ActsInSchool::setupAdmin($a);
    $names = function (Testable $index): array {
        $table = $index->viewData('table');

        return $table instanceof TableView ? array_map(fn ($row): string => $row instanceof Student ? $row->first_name.' '.$row->status->value : '', $table->rows) : [];
    };

    // A student who left this year is in the year's list, told apart by status, and found by search.
    $index = Livewire::test(StudentIndex::class);
    expect($names($index))->toEqualCanonicalizing(['Stays active', 'Leaver left']);
    $index->set('search', 'leaver');
    expect($names($index))->toBe(['Leaver left']);
    $index->assertSee(__('people.students.status.left'));

    // A student with no enrolment this year, and a leaver with none, are on the not-enrolled list.
    $none = Livewire::test(StudentIndex::class)->set('enrolment', 'none');
    expect($names($none))->toEqualCanonicalizing(['Unenrolled active', 'Never left']);
});

it('links each skipped student on the promotion screen to enrol in a year', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $students = inSchool($a, fn (): array => [
        'moves' => yearEndStudent('Moves', $s['va']),
        'repeats' => yearEndStudent('Repeats', $s['va']),
        'top' => yearEndStudent('Top', $s['via']),
        'gone' => yearEndStudent('Gone', $s['vb']),
    ]);
    inSchool($a, fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-30'], $students['gone']));
    ActsInSchool::setupAdmin($a);
    $link = fn (Student $student): string => route('people.students.enrol', ['school' => $a, 'student' => $student, 'year' => $s['next']->id], false);

    // The years, the sections (there already), the map (V-A and V-B to VI-A; VI to nothing), the exceptions.
    $page = Livewire::test(PromoteScreen::class)->call('next')->call('next')
        ->set("map.{$s['va']->id}", $s['nextVia']->id)->set("map.{$s['vb']->id}", $s['nextVia']->id)->set("map.{$s['via']->id}", '')->call('next')
        ->set('except', [$students['repeats']->id])->call('next')->assertSet('step', 4);

    $page->call('save')->assertSet('step', 5)->assertHasNoErrors();
    $html = $page->html();

    // Kept back and not promoted (no section mapped): each links to its record's Enrol in a year, for the next year.
    expect($html)->toContain(e($link($students['repeats'])))
        ->and($html)->toContain(e($link($students['top'])))
        // A leaver cannot be enrolled, and the promoted are enrolled already: no link.
        ->and($html)->not->toContain(e($link($students['gone'])))
        ->and($html)->not->toContain(e($link($students['moves'])))
        // A school that does not use Fees is told nothing about payment plans.
        ->and($html)->not->toContain(e(__('people.promotion.done_fees')));
});

it('says after a promotion that every promoted student starts on the default plan, where the school uses Fees', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    inSchool($a, function () use ($s): void {
        yearEndStudent('Moves', $s['va']);
        SchoolModule::query()->updateOrCreate(['module_key' => 'fees'], ['enabled_at' => now()]);
    });
    app()->forgetInstance(SchoolModules::class);
    ActsInSchool::setupAdmin($a);
    $note = (string) __('people.promotion.done_fees');
    expect($note)->toContain('default payment plan')->toContain('no extra fees');

    // One promoted: the result says it, once the run is done and not before.
    $page = Livewire::test(PromoteScreen::class)->call('next')->call('next')
        ->set("map.{$s['va']->id}", $s['nextVia']->id)->set("map.{$s['vb']->id}", '')->set("map.{$s['via']->id}", '')->call('next')->call('next');
    $page->assertSet('step', 4)->assertDontSee($note)->call('save')->assertSet('step', 5)
        ->assertSee(trans_choice('people.promotion.done', 1))->assertSee($note);
});

it('lists the new routes in the screen permissions map', function (): void {
    expect(ScreenPermissions::routePermission(MarkLeftScreen::class))->toBe('people.student.manage')
        ->and(ScreenPermissions::routePermission(EnrolScreen::class))->toBe('people.student.manage')
        ->and(ScreenPermissions::routePermission(ReadmitScreen::class))->toBe('people.student.readmit')
        ->and(array_map(fn ($route): string => $route->uri(), [
            ...ScreenPermissions::routesOf(MarkLeftScreen::class), ...ScreenPermissions::routesOf(EnrolScreen::class), ...ScreenPermissions::routesOf(ReadmitScreen::class),
        ]))->toBe(['s/{school}/students/{student}/leave', 's/{school}/students/{student}/enrol', 's/{school}/students/{student}/readmit']);
});

it('returns no other school\'s student on any of the three screens', function (): void {
    [$a, $b] = twoSchools();
    yearEndSetup($a);
    $other = inSchool($b, fn (): Student => Student::factory()->create(['status' => StudentStatus::Left]));
    $elsewhere = inSchool($b, fn (): Student => Student::factory()->create());
    $admin = ActsInSchool::setupAdmin($a);
    ActsInSchool::none();

    // Positive control: the same paths open for school A's own students.
    $own = inSchool($a, fn (): Student => Student::factory()->create());
    $ownLeft = inSchool($a, fn (): Student => Student::factory()->create(['status' => StudentStatus::Left]));

    http()->actingAs($admin, 'web');
    foreach (['leave' => [$elsewhere, $own], 'enrol' => [$elsewhere, $own], 'readmit' => [$other, $ownLeft]] as $screen => [$theirs, $ours]) {
        http()->get(yearEndPath($a, $ours, $screen))->assertOk();
        http()->get(yearEndPath($a, $theirs, $screen))->assertNotFound();
    }

    expect(inSchool($b, fn (): array => [Student::query()->findOrFail($other->id)->status, Student::query()->findOrFail($elsewhere->id)->status]))
        ->toBe([StudentStatus::Left, StudentStatus::Active]);
});

it('leaves the caller\'s student as it was when SaveStudent refuses after filling it', function (): void {
    [$a] = twoSchools();
    $s = yearEndSetup($a);
    $pema = inSchool($a, function () use ($s): Student {
        $pema = yearEndStudent('Pema', $s['va']);
        app(EnrolStudent::class)->handle($pema, $s['nextVa'], CarbonImmutable::parse('2027-01-01'));

        return $pema->refresh();
    });
    ActsInSchool::setupAdmin($a);
    // The coming-year void is refused only after the student row was filled and saved inside the transaction.
    app()->instance(EnrolmentChangeGate::class, new class implements EnrolmentChangeGate
    {
        public function refusalToVoid(Enrolment $enrolment): FieldError
        {
            return new FieldError('enrolment', 'fees.enrolment.has_money');
        }

        public function refusalToMoveJoiningDay(Enrolment $enrolment, CarbonImmutable $to): ?FieldError
        {
            return null;
        }
    });

    expect(refusedWith(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-31', 'upcoming_enrolment' => 'void', 'first_name' => 'Renamed'], $pema)))
        ->toBe('enrolment|fees.enrolment.has_money')
        ->and([$pema->status, $pema->first_name, $pema->isDirty()])->toBe([StudentStatus::Active, 'Pema', false])
        ->and(Student::query()->findOrFail($pema->id)->status)->toBe(StudentStatus::Active);

    // A save that commits shows on the caller's copy, as stored.
    $saved = app(SaveStudent::class)->handle(['first_name' => 'Pemba'], $pema);
    expect($saved)->toBe($pema)
        ->and([$pema->first_name, $pema->isDirty(), $pema->exists])->toBe(['Pemba', false, true]);
});

it('refuses a section and a student of another school forged into each of the three pages', function (): void {
    [$a, $b] = twoSchools();
    $s = yearEndSetup($a);
    $theirs = inSchool($b, function (): array {
        $year = AcademicYear::factory()->current()->create(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);

        return ['section' => sectionIn($year, SchoolClass::factory()->create(), 'A'), 'student' => Student::factory()->create()];
    });
    [$active, $left] = inSchool($a, function () use ($s): array {
        $left = yearEndStudent('Left', $s['va']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-30'], $left);

        return [yearEndStudent('Active'), $left];
    });
    ActsInSchool::setupAdmin($a);

    // Another school's section is no section here: refused under the field, and nothing is written.
    Livewire::test(EnrolScreen::class, ['student' => $active])->set('section', $theirs['section']->id)->call('save')
        ->assertSee(__('people.enrol.section_required'))->assertHasErrors(['section']);
    Livewire::test(ReadmitScreen::class, ['student' => $left])->set('section', $theirs['section']->id)->set('returnOn', '2026-08-03')->call('save')
        ->assertSee(__('people.readmit.section_required'))->assertHasErrors(['section']);
    expect(Enrolment::query()->where('student_id', $active->id)->exists())->toBeFalse()
        ->and(Student::query()->findOrFail($left->id)->status)->toBe(StudentStatus::Left);

    // The student is locked state: no page can be pointed at another school's student (or any other).
    foreach ([[MarkLeftScreen::class, $active], [EnrolScreen::class, $active], [ReadmitScreen::class, $left]] as [$page, $student]) {
        $screen = Livewire::test($page, ['student' => $student]);
        expect(fn () => $screen->set('recordId', $theirs['student']->id))->toThrow(CannotUpdateLockedPropertyException::class);
    }
    expect(inSchool($b, fn () => Student::query()->findOrFail($theirs['student']->id)->status))->toBe(StudentStatus::Active);
});
