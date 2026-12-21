<?php

declare(strict_types=1);

use App\Modules\People\Actions\CancelLeavingDay;
use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\SettleLeavingDays;
use App\Modules\People\Contracts\LeavingDayWatcher;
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
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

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

/** A watcher that keeps what it was told, bound in place of the module's. */
function aheadWatcher(): object
{
    $watcher = new class implements LeavingDayWatcher
    {
        /** @var list<string> */
        public array $moved = [];

        public function moved(Enrolment $enrolment, CarbonImmutable $from): void
        {
            $this->moved[] = $enrolment->id.'|'.$from->toDateString();
        }
    };
    app()->instance(LeavingDayWatcher::class, $watcher);

    return $watcher;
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

it('changes or cancels the day while it has not come, telling the watcher the day that went', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $watcher = aheadWatcher();
        $s = aheadStudent();
        $id = $s['enrolment']->id;

        // Nothing pending yet.
        expect(aheadRefusal(fn () => app(CancelLeavingDay::class)->handle($s['student'])))->toBe('left_on|people.leaving.none_pending');

        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], $s['student']);
        expect($watcher->moved)->toBe([]);
        // The same day again is no change.
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-20'], $s['student']);
        expect($watcher->moved)->toBe([]);

        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-11-05'], $s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['active', 'active', null, '2026-11-05', [['2026-03-01', null]]])
            ->and($watcher->moved)->toBe(["{$id}|2026-10-20"]);

        app(CancelLeavingDay::class)->handle($s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['active', 'active', null, '', [['2026-03-01', null]]])
            ->and($watcher->moved)->toBe(["{$id}|2026-10-20", "{$id}|2026-11-05"]);

        // Moved to today: they leave at once, and the day in advance went.
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-11-05'], $s['student']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-10'], $s['student']);
        expect(aheadState($s['student'], $s['enrolment']))->toBe(['left', 'left', '2026-09-10', '', [['2026-03-01', '2026-09-10']]])
            ->and($watcher->moved)->toBe(["{$id}|2026-10-20", "{$id}|2026-11-05", "{$id}|2026-11-05"]);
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
    $watcher = inSchool($school, fn (): object => aheadWatcher());

    // On the day itself they still attend.
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-20 23:00:00', 'Asia/Thimphu'));
    expect(inSchool($school, fn (): array => aheadState($s['student'], $s['enrolment'])))->toBe(['active', 'active', null, '2026-10-20', [['2026-03-01', null]]]);

    // The day after, another school entered changes nothing here; this one entered settles it.
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-21 00:30:00', 'Asia/Thimphu'));
    inSchool($other, fn (): int => 0);
    expect(inSchool($school, fn (): array => aheadState($s['student'], $s['enrolment'])))->toBe(['left', 'left', '2026-10-20', '', [['2026-03-01', '2026-10-20']]])
        ->and(bindingsIn($school))->toBe([])
        // The day did not change: nothing for the watcher.
        ->and($watcher->moved)->toBe([])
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
