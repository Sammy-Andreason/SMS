<?php

declare(strict_types=1);

use App\Modules\People\Actions\CancelLeavingDay;
use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\SettleLeavingDays;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;

/*
 * A leaving day recorded in advance (the accountant, 2026-12-21): the student stays active and in their section until
 * the day has passed, the day can be changed or cancelled until then, and from the day after they have left, with no
 * nightly job (SettleLeavingDays runs when a school is entered).
 */

// Noon in Thimphu on 10 September 2026, inside the 2026 year (1 March to 15 December).
beforeEach(function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-09-10 12:00:00', 'Asia/Thimphu'));
});

/**
 * A student of the current school in V-A of the current 2026 year from 1 March, with V-B beside it.
 *
 * @param  array<string, mixed>  $extra
 * @return array{student: Student, enrolment: Enrolment, a: Section, b: Section, year: AcademicYear}
 */
function aheadStudent(array $extra = []): array
{
    ['year' => $year, 'five' => $five] = yearAndClassV();
    $a = sectionIn($year, $five, 'A');
    $b = sectionIn($year, $five, 'B');
    $student = app(SaveStudent::class)->handle(['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => 'A-001', ...$extra]);

    return ['student' => $student, 'enrolment' => app(EnrolStudent::class)->handle($student, $a, CarbonImmutable::parse('2026-03-01')), 'a' => $a, 'b' => $b, 'year' => $year];
}

/** @return array{string, string|null, string|null, string, list<array{string, string|null}>} student status, enrolment status, left_on, leaving_on, placements */
function aheadState(Student $student, Enrolment $enrolment): array
{
    $stored = Enrolment::query()->findOrFail($enrolment->id);

    return [
        Student::query()->findOrFail($student->id)->status->value,
        $stored->status->value,
        $stored->left_on?->toDateString(),
        (string) $stored->leaving_on?->toDateString(),
        array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get()
            ->map(fn (EnrolmentPlacement $p): array => [$p->starts_on->toDateString(), $p->ends_on?->toDateString()])->all()),
    ];
}

function aheadRefusal(Closure $act): ?string
{
    try {
        $act();
    } catch (FieldError $e) {
        expect(__($e->messageKey))->not->toBe($e->messageKey);

        return $e->field.'|'.$e->messageKey;
    }

    return null;
}

it('keeps a student active and in their section when the leaving day has not come yet', function (): void {
    [$school] = twoSchools();

    inSchool($school, function () use ($school): void {
        $s = aheadStudent(['email' => 'pema@example.com', 'login_enabled' => true]);
        app(IdentityBinder::class)->onVerified(identifierOf('pema@example.com'));

        $saved = app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], Student::query()->findOrFail($s['student']->id));

        expect(aheadState($s['student'], $s['enrolment']))->toBe(['active', 'active', null, '2026-10-20', [['2026-03-01', null]]])
            ->and($saved->status)->toBe(StudentStatus::Active)
            // Still at the school: the sign-in stays.
            ->and(bindingsIn($school))->toHaveCount(1);

        // Tomorrow is the first day in advance; today leaves at once, as before.
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-11'], $s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['active', 'active', null, '2026-09-11', [['2026-03-01', null]]]);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-10'], $s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['left', 'left', '2026-09-10', '', [['2026-03-01', '2026-09-10']]]);
    });
});

it('refuses a day in advance that is after the year, before the joining day, or for a student in no class', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = aheadStudent();
        app(ChangeSection::class)->handle($s['enrolment'], $s['b'], CarbonImmutable::parse('2026-09-12'));
        $loose = app(SaveStudent::class)->handle(['first_name' => 'Dawa', 'last_name' => 'Dorji', 'admission_no' => 'A-002']);

        expect(aheadRefusal(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-12-16'], $s['student'])))->toBe('left_on|people.student.left_on_after_year')
            // Before the section they are placed in next begins.
            ->and(aheadRefusal(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-11'], $s['student'])))->toBe('left_on|people.student.left_on_too_early')
            ->and(aheadRefusal(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-11'], $loose)))->toBe('left_on|people.student.left_on_ahead_no_class')
            ->and(Student::query()->findOrFail($loose->id)->status)->toBe(StudentStatus::Active)
            ->and(Enrolment::query()->findOrFail($s['enrolment']->id)->leaving_on)->toBeNull();

        // The year's last day is the last day that can be given in advance.
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-12-15'], $s['student']);
        expect(Enrolment::query()->findOrFail($s['enrolment']->id)->leaving_on?->toDateString())->toBe('2026-12-15');
        // A student in no class still leaves today.
        app(SaveStudent::class)->handle(['status' => 'left'], $loose);
        expect(Student::query()->findOrFail($loose->id)->status)->toBe(StudentStatus::Left);
    });
});

it('still takes a past day after the year has ended', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = aheadStudent();
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-20 12:00:00', 'Asia/Thimphu'));

        expect(aheadRefusal(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-12-21'], $s['student'])))->toBe('left_on|people.student.left_on_after_year');
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-12-20'], $s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['left', 'left', '2026-12-20', '', [['2026-03-01', '2026-12-20']]]);
    });
});

it('changes or cancels the day while it has not come', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = aheadStudent();

        // Nothing pending yet.
        expect(aheadRefusal(fn () => app(CancelLeavingDay::class)->handle($s['student'])))->toBe('left_on|people.leaving.none_pending');

        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], $s['student']);

        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-11-05'], $s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['active', 'active', null, '2026-11-05', [['2026-03-01', null]]]);

        app(CancelLeavingDay::class)->handle($s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['active', 'active', null, '', [['2026-03-01', null]]]);

        // Moved to today: they leave at once, and the day in advance went.
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-11-05'], $s['student']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-10'], $s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['left', 'left', '2026-09-10', '', [['2026-03-01', '2026-09-10']]]);
    });
});

it('turns the student into a leaver once the day has passed, when the school is next entered', function (): void {
    [$school, $other] = twoSchools();

    $s = inSchool($school, function (): array {
        $s = aheadStudent(['email' => 'pema@example.com', 'login_enabled' => true]);
        app(IdentityBinder::class)->onVerified(identifierOf('pema@example.com'));
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], $s['student']);

        return $s;
    });

    // On the day itself they still attend.
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-20 23:00:00', 'Asia/Thimphu'));
    expect(inSchool($school, fn (): array => aheadState($s['student'], $s['enrolment'])))->toBe(['active', 'active', null, '2026-10-20', [['2026-03-01', null]]]);

    // The day after, another school entered changes nothing here; this one entered settles it.
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-21 00:30:00', 'Asia/Thimphu'));
    inSchool($other, fn (): int => 0);
    expect(inSchool($school, fn (): array => aheadState($s['student'], $s['enrolment'])))->toBe(['left', 'left', '2026-10-20', '', [['2026-03-01', '2026-10-20']]])
        ->and(bindingsIn($school))->toBe([])
        // Nothing left to settle.
        ->and(inSchool($school, fn (): int => app(SettleLeavingDays::class)->handle()))->toBe(0);

    // From there on they are a leaver like any other: a cancel finds nothing, a re-admission works.
    inSchool($school, function () use ($s): void {
        expect(aheadRefusal(fn () => app(CancelLeavingDay::class)->handle($s['student'])))->toBe('left_on|people.leaving.none_pending');
        app(ReadmitStudent::class)->handle(Student::query()->findOrFail($s['student']->id), $s['b'], CarbonImmutable::parse('2026-10-26'));
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['active', 'active', null, '', [['2026-03-01', '2026-10-20'], ['2026-10-26', null]]]);
    });
});

it('settles a day that passed however the enrolment changed meanwhile', function (): void {
    [$school] = twoSchools();

    $s = inSchool($school, function (): array {
        $s = aheadStudent();
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], $s['student']);
        // A section change dated after the leaving day, and an enrolment for the coming year made since.
        app(ChangeSection::class)->handle($s['enrolment'], $s['b'], CarbonImmutable::parse('2026-10-25'));
        $y27 = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $next = app(EnrolStudent::class)->handle($s['student'], Section::factory()->create(['academic_year_id' => $y27->id, 'class_id' => $six->id, 'name' => 'A']), CarbonImmutable::parse('2027-03-01'));

        return [...$s, 'next' => $next];
    });

    Carbon::setTestNow(CarbonImmutable::parse('2026-11-02 09:00:00', 'Asia/Thimphu'));
    inSchool($school, function () use ($s): void {
        // The open placement began after the day: it ends on its own first day, never before it began.
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['left', 'left', '2026-10-25', '', [['2026-03-01', '2026-10-24'], ['2026-10-25', '2026-10-25']]])
            // The coming year's enrolment is closed from its first day, as a leaver's is.
            ->and(aheadState($s['student'], $s['next']))->toBe(['left', 'left', '2027-03-01', '', [['2027-03-01', '2027-03-01']]]);
    });
});

it('applies the choice for a coming-year enrolment when the day is recorded, and voids a closed one when it is cancelled', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = aheadStudent();
        $y27 = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $next = app(EnrolStudent::class)->handle($s['student'], Section::factory()->create(['academic_year_id' => $y27->id, 'class_id' => $six->id, 'name' => 'A']), CarbonImmutable::parse('2027-03-01'));

        expect(aheadRefusal(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], $s['student'])))->toBe('upcoming_enrolment|people.student.upcoming_enrolment_required')
            ->and(Enrolment::query()->findOrFail($s['enrolment']->id)->leaving_on)->toBeNull();

        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20', 'upcoming_enrolment' => 'close'], $s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['active', 'active', null, '2026-10-20', [['2026-03-01', null]]])
            ->and(Enrolment::query()->findOrFail($next->id)->status)->toBe(EnrolmentStatus::Left);

        // Cancelled: the closed coming-year enrolment is voided, so they can be enrolled or promoted there again.
        app(CancelLeavingDay::class)->handle($s['student']);
        expect(Enrolment::query()->findOrFail($next->id)->status)->toBe(EnrolmentStatus::Void)
            ->and(Enrolment::query()->findOrFail($s['enrolment']->id)->leaving_on)->toBeNull();
    });
});

it('does not cancel a day that has already passed', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = aheadStudent();
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], $s['student']);
        Carbon::setTestNow(CarbonImmutable::parse('2026-10-21 09:00:00', 'Asia/Thimphu'));

        // Not yet settled (the school was entered before the day passed): the cancel is refused all the same.
        expect(aheadRefusal(fn () => app(CancelLeavingDay::class)->handle($s['student'])))->toBe('left_on|people.leaving.none_pending')
            ->and(app(SettleLeavingDays::class)->handle())->toBe(1)
            ->and(aheadState($s['student'], $s['enrolment'])[0])->toBe('left');
    });
});

it('puts students already marked as left for a day still to come back among the active, in every school', function (): void {
    [$school, $other] = twoSchools();

    // The old way: left at once, the enrolment and its placement closed on a day that has not come.
    $old = function (string $day): array {
        $s = aheadStudent(['email' => 'pema@example.com', 'login_enabled' => true]);
        app(IdentityBinder::class)->onVerified(identifierOf('pema@example.com'));
        $y27 = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $next = app(EnrolStudent::class)->handle($s['student'], Section::factory()->create(['academic_year_id' => $y27->id, 'class_id' => $six->id, 'name' => 'A']), CarbonImmutable::parse('2027-03-01'));
        Student::query()->findOrFail($s['student']->id)->fill(['status' => StudentStatus::Left])->save();
        EnrolmentPlacement::query()->where('enrolment_id', $s['enrolment']->id)->firstOrFail()->fill(['ends_on' => $day])->save();
        Enrolment::query()->findOrFail($s['enrolment']->id)->fill(['status' => EnrolmentStatus::Left, 'left_on' => $day])->save();
        // Enrolled ahead in the coming year, which the old leaving closed: on its first day, or on the leaving day
        // when that is later.
        $closedOn = max($day, '2027-03-01');
        EnrolmentPlacement::query()->where('enrolment_id', $next->id)->firstOrFail()->fill(['ends_on' => $closedOn])->save();
        Enrolment::query()->findOrFail($next->id)->fill(['status' => EnrolmentStatus::Left, 'left_on' => $closedOn])->save();
        // One who really left, on a day that has come: not touched.
        $gone = app(SaveStudent::class)->handle(['first_name' => 'Dawa', 'last_name' => 'Dorji', 'admission_no' => 'A-002']);
        $was = app(EnrolStudent::class)->handle($gone, $s['a'], CarbonImmutable::parse('2026-03-01'));
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-01'], $gone);

        return [...$s, 'gone' => $gone, 'was' => $was, 'next' => $next];
    };
    $within = inSchool($school, fn (): array => $old('2026-11-30'));
    $after = inSchool($other, fn (): array => $old('2027-06-01'));
    expect(bindingsIn($school))->toBe([]);

    $migration = require base_path('app/Modules/People/Database/Migrations/2027_01_28_000002_keep_leaving_days_still_to_come_in_advance.php');
    if (! $migration instanceof Migration || ! method_exists($migration, 'up')) {
        throw new LogicException('Not a migration.');
    }
    $migration->up();
    $leftAlone = get_object_vars($migration)['leftAlone'] ?? null;
    // Run again: nothing more to do.
    $migration->up();

    // One student in one school had a day after the year's last day: counted, a number per school and no name.
    expect(is_array($leftAlone) ? array_sum($leftAlone) : null)->toBe(1)
        ->and(is_array($leftAlone) ? count($leftAlone) : null)->toBe(School::query()->count());

    // A day within the year is kept in advance; one after the year's last day is left exactly as the office recorded it.
    expect(inSchool($school, fn (): array => aheadState($within['student'], $within['enrolment'])))->toBe(['active', 'active', null, '2026-11-30', [['2026-03-01', null]]])
        ->and(inSchool($other, fn (): array => aheadState($after['student'], $after['enrolment'])))->toBe(['left', 'left', '2027-06-01', '', [['2026-03-01', '2027-06-01']]])
        // Their coming year stays closed, in both.
        ->and(inSchool($other, fn (): array => aheadState($after['student'], $after['next'])))->toBe(['left', 'left', '2027-06-01', '', [['2027-03-01', '2027-06-01']]])
        ->and(inSchool($school, fn (): array => aheadState($within['student'], $within['next'])))->toBe(['active', 'left', '2027-03-01', '', [['2027-03-01', '2027-03-01']]])
        ->and(inSchool($school, fn (): array => aheadState($within['gone'], $within['was'])))->toBe(['left', 'left', '2026-09-01', '', [['2026-03-01', '2026-09-01']]])
        // The sign-in is back.
        ->and(bindingsIn($school))->toHaveCount(1);
});

it('settles the others when one student cannot be settled, reports that one, and does not let their day be moved', function (): void {
    [$school] = twoSchools();
    Exceptions::fake();
    // The first student's save as a leaver fails, for as long as $fails says so.
    $failing = new ArrayObject(['on' => true, 'student' => '']);
    Student::saving(function (Student $student) use ($failing): void {
        if ($failing['on'] === true && $student->id === $failing['student'] && $student->status === StudentStatus::Left) {
            throw new RuntimeException('This student cannot be saved.');
        }
    });

    [$first, $second] = inSchool($school, function (): array {
        $first = aheadStudent();
        $other = app(SaveStudent::class)->handle(['first_name' => 'Dawa', 'last_name' => 'Dorji', 'admission_no' => 'A-002']);
        $second = ['student' => $other, 'enrolment' => app(EnrolStudent::class)->handle($other, $first['a'], CarbonImmutable::parse('2026-03-01'))];
        foreach ([$first, $second] as $one) {
            app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], $one['student']);
        }

        return [$first, $second];
    });
    $failing['student'] = $first['student']->id;

    // 25 October: the first cannot be settled and stays as they were; the second has left all the same.
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-25 09:00:00', 'Asia/Thimphu'));
    expect(inSchool($school, fn (): array => [aheadState($first['student'], $first['enrolment']), aheadState($second['student'], $second['enrolment'])]))->toBe([
        ['active', 'active', null, '2026-10-20', [['2026-03-01', null]]],
        ['left', 'left', '2026-10-20', '', [['2026-03-01', '2026-10-20']]],
    ]);
    // Reported, each time it is tried.
    Exceptions::assertReported(RuntimeException::class);

    // The day has passed: it is not moved forward, whatever is asked; a day that has come still closes the student.
    inSchool($school, function () use ($first): void {
        expect(aheadRefusal(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-11-30'], Student::query()->findOrFail($first['student']->id))))
            ->toBe('left_on|people.student.leaving_day_passed')
            ->and(aheadState($first['student'], $first['enrolment'])[3])->toBe('2026-10-20');
    });

    // Once whatever stopped it is gone, the next entry settles them on their day.
    $failing['on'] = false;
    expect(inSchool($school, fn (): array => aheadState($first['student'], $first['enrolment'])))->toBe(['left', 'left', '2026-10-20', '', [['2026-03-01', '2026-10-20']]]);
});
