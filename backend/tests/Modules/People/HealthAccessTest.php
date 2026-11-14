<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveQuestionnaire;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\Models\Student;
use App\Modules\People\Questionnaires\Nps2027;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ActsInSchool;

/**
 * A school with a current year, class V with sections A and B, each with its own class facilitator, and a student
 * placed in V-A who has health answers.
 *
 * @return array{school: School, student: Student, a: Section, b: Section, facilitatorA: User, facilitatorB: User}
 */
function healthSetup(): array
{
    $school = School::factory()->create();
    $facilitatorA = ActsInSchool::userWithRole($school, Role::Facilitator, 'fa@example.com');
    $facilitatorB = ActsInSchool::userWithRole($school, Role::Facilitator, 'fb@example.com');
    $staffA = ActsInSchool::staffOf($school, 'fa@example.com');
    $staffB = ActsInSchool::staffOf($school, 'fb@example.com');

    return inSchool($school, function () use ($school, $staffA, $staffB, $facilitatorA, $facilitatorB): array {
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $a = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A', 'class_facilitator_staff_id' => $staffA->id]);
        $b = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'B', 'class_facilitator_staff_id' => $staffB->id]);
        $student = Student::factory()->create();
        app(EnrolStudent::class)->handle($student, $a, CarbonImmutable::parse('2026-03-01'));
        app(SaveQuestionnaire::class)->handle($student, Nps2027::KEY, [
            'allergies' => ['details' => 'Bee stings'],
            'health' => ['condition' => 'yes', 'condition_details' => 'Asthma'],
            'learning_goals' => ['goals' => 'Reading'],
        ]);

        return ['school' => $school, 'student' => $student, 'a' => $a, 'b' => $b, 'facilitatorA' => $facilitatorA, 'facilitatorB' => $facilitatorB];
    });
}

function healthViews(School $school, Student $student): int
{
    return inSchool($school, fn (): int => count(dbStrings("select id from audit_events where action = 'people.student.health.viewed' and subject_id = ?", [$student->id])));
}

/**
 * Signs $user in to $school and asks HealthAccess; the answers read, or null when refused.
 *
 * @return array<string, mixed>|null
 */
function healthReadAs(School $school, User $user, Student $student): ?array
{
    ActsInSchool::signedIn($school, $user);

    try {
        $canView = app(HealthAccess::class)->canView($student);
        $answers = app(HealthAccess::class)->read($student);
        expect($canView)->toBeTrue();

        return $answers;
    } catch (AuthorizationException) {
        expect(app(HealthAccess::class)->canView($student))->toBeFalse();

        return null;
    } finally {
        ActsInSchool::none();
    }
}

it('lets the school admin and principal read health answers, and audits each read', function (): void {
    $s = healthSetup();

    $expected = [Nps2027::KEY => [
        'allergies' => ['details' => 'Bee stings'],
        'health' => ['condition' => 'yes', 'condition_details' => 'Asthma'],
    ]];

    foreach ([Role::SchoolAdmin, Role::Principal] as $role) {
        $user = ActsInSchool::userWithRole($s['school'], $role);
        $before = healthViews($s['school'], $s['student']);

        // The profile answers are not part of the health read.
        expect(healthReadAs($s['school'], $user, $s['student']))->toBe($expected)
            ->and(healthViews($s['school'], $s['student']))->toBe($before + 1);

        $event = inSchool($s['school'], fn (): array => dbRow("select actor_user_id, actor_role, \"before\", \"after\" from audit_events where action = 'people.student.health.viewed' and subject_id = ? order by occurred_at desc, id desc limit 1", [$s['student']->id]));
        expect($event['actor_user_id'])->toBe($user->id)
            ->and($event['actor_role'])->toBe($role->value)
            ->and($event['after'])->toBeNull();
    }

    // The permission itself: admin and principal, and no other role (a facilitator's access is per student).
    $admin = ActsInSchool::userWithRole($s['school'], Role::SchoolAdmin);
    ActsInSchool::signedIn($s['school'], $admin);
    expect(Gate::forUser($admin)->allows(HealthAccess::PERMISSION))->toBeTrue();
    ActsInSchool::none();
    ActsInSchool::signedIn($s['school'], $s['facilitatorA']);
    expect(Gate::forUser($s['facilitatorA'])->allows(HealthAccess::PERMISSION))->toBeFalse();
    ActsInSchool::none();
});

it('lets a class facilitator read health answers only for students in their own section', function (): void {
    $s = healthSetup();

    expect(healthReadAs($s['school'], $s['facilitatorA'], $s['student']))->toHaveKey(Nps2027::KEY)
        ->and(healthViews($s['school'], $s['student']))->toBe(1);

    // Another student of the school, in no section of theirs.
    $other = inSchool($s['school'], function () use ($s): Student {
        $student = Student::factory()->create();
        app(EnrolStudent::class)->handle($student, $s['b'], CarbonImmutable::parse('2026-03-01'));

        return $student;
    });
    expect(healthReadAs($s['school'], $s['facilitatorA'], $other))->toBeNull();

    // Moved to V-B: facilitator A loses access, B gains it.
    inSchool($s['school'], function () use ($s): void {
        $enrolment = $s['student']->currentEnrolment()->firstOrFail();
        app(ChangeSection::class)->handle($enrolment, $s['b'], CarbonImmutable::parse('2026-06-01'));
    });
    expect(healthReadAs($s['school'], $s['facilitatorA'], $s['student']))->toBeNull()
        ->and(healthReadAs($s['school'], $s['facilitatorB'], $s['student']))->toHaveKey(Nps2027::KEY);

    // A section of a year that is not the current one gives its class facilitator nothing.
    $ahead = inSchool($s['school'], function () use ($s): Student {
        $staffA = Section::query()->findOrFail($s['a']->id)->class_facilitator_staff_id;
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $section = Section::factory()->create(['academic_year_id' => $next->id, 'class_id' => $s['a']->class_id, 'name' => 'A', 'class_facilitator_staff_id' => $staffA]);
        $student = Student::factory()->create();
        app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse('2027-03-01'));

        return $student;
    });
    expect(healthReadAs($s['school'], $s['facilitatorA'], $ahead))->toBeNull();

    // A voided enrolment counts for nothing.
    inSchool($s['school'], function () use ($s): void {
        $enrolment = $s['student']->currentEnrolment()->firstOrFail();
        app(VoidEnrolment::class)->handle($enrolment, CarbonImmutable::parse('2026-06-02'));
    });
    expect(healthReadAs($s['school'], $s['facilitatorB'], $s['student']))->toBeNull();
});

it('refuses a librarian, an accountant and another section\'s facilitator', function (): void {
    $s = healthSetup();

    $refused = [
        ActsInSchool::userWithRole($s['school'], Role::Librarian),
        ActsInSchool::userWithRole($s['school'], Role::Accountant),
        $s['facilitatorB'],
        // A guardian and the student themself are not staff.
        ActsInSchool::userWithRole($s['school'], Role::Parent),
    ];

    foreach ($refused as $user) {
        expect(healthReadAs($s['school'], $user, $s['student']))->toBeNull();
    }

    // Nothing was read, so nothing was audited as read; and no one signed in sees nothing.
    expect(healthViews($s['school'], $s['student']))->toBe(0)
        ->and(inSchool($s['school'], fn (): bool => app(HealthAccess::class)->canView($s['student'])))->toBeFalse();

    // The admin of another school cannot read this school's student.
    $elsewhere = School::factory()->create();
    $otherAdmin = ActsInSchool::userWithRole($elsewhere, Role::SchoolAdmin);
    expect(healthReadAs($elsewhere, $otherAdmin, $s['student']))->toBeNull();
});

it('follows the placement of today, not one dated ahead or one that has ended', function (): void {
    Carbon::setTestNow('2026-06-01 10:00:00');

    try {
        $s = healthSetup();

        // A move to V-B dated next week: until then the student is still in V-A.
        inSchool($s['school'], function () use ($s): void {
            app(ChangeSection::class)->handle($s['student']->currentEnrolment()->firstOrFail(), $s['b'], CarbonImmutable::parse('2026-06-08'));
        });
        expect(healthReadAs($s['school'], $s['facilitatorA'], $s['student']))->toHaveKey(Nps2027::KEY)
            ->and(healthReadAs($s['school'], $s['facilitatorB'], $s['student']))->toBeNull();

        // From the day of the move, the other way round.
        Carbon::setTestNow('2026-06-08 10:00:00');
        expect(healthReadAs($s['school'], $s['facilitatorA'], $s['student']))->toBeNull()
            ->and(healthReadAs($s['school'], $s['facilitatorB'], $s['student']))->toHaveKey(Nps2027::KEY);

        // A student who joins V-A only next month is not facilitator A's yet.
        $joining = inSchool($s['school'], function () use ($s): Student {
            $student = Student::factory()->create();
            app(EnrolStudent::class)->handle($student, $s['a'], CarbonImmutable::parse('2026-07-01'));

            return $student;
        });
        expect(healthReadAs($s['school'], $s['facilitatorA'], $joining))->toBeNull();
    } finally {
        Carbon::setTestNow();
    }
});

it('gives nothing through an open placement of a void enrolment or in a void section', function (): void {
    $s = healthSetup();
    expect(healthReadAs($s['school'], $s['facilitatorA'], $s['student']))->toHaveKey(Nps2027::KEY);

    // Set directly, so the placement stays open: only the status conditions stand in the way.
    inSchool($s['school'], fn () => DB::table('sections')->where('id', $s['a']->id)->update(['status' => 'void']));
    expect(healthReadAs($s['school'], $s['facilitatorA'], $s['student']))->toBeNull();

    inSchool($s['school'], function () use ($s): void {
        DB::table('sections')->where('id', $s['a']->id)->update(['status' => 'active']);
        DB::table('enrolments')->where('student_id', $s['student']->id)->update(['status' => 'void']);
    });
    expect(healthReadAs($s['school'], $s['facilitatorA'], $s['student']))->toBeNull();
});
