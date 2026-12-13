<?php

declare(strict_types=1);

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\Role;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/** $student enrolled in $section's year and class, placed in $section unless $placed is false. */
function appEnrol(Section $section, Student $student, bool $placed = true, EnrolmentStatus $status = EnrolmentStatus::Active): Enrolment
{
    $enrolment = Enrolment::factory()->create([
        'student_id' => $student->id,
        'academic_year_id' => $section->academic_year_id,
        'class_id' => $section->class_id,
        'status' => $status,
        'left_on' => $status === EnrolmentStatus::Left ? '2026-06-01' : null,
    ]);
    if ($placed) {
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $section->id]);
    }

    return $enrolment;
}

/** A child of $guardian by a current link. */
function appChildOf(Guardian $guardian, string $firstName): Student
{
    $student = Student::factory()->create(['first_name' => $firstName, 'last_name' => 'Wangmo']);
    GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $student->id]);

    return $student;
}

/**
 * The first names of a children page.
 *
 * @return list<string>
 */
function appChildNames(string $token, string $schoolId, string $query = ''): array
{
    $names = http()->withToken($token)->getJson("/api/v1/schools/{$schoolId}/children{$query}")->assertOk()->json('data.*.first_name');

    return array_values(array_filter(is_array($names) ? $names : [], 'is_string'));
}

it('lists only this guardian\'s current children in this school', function (): void {
    [$a, $b] = twoSchools();
    $ids = inSchool($a, function (): array {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $section = sectionIn($year, $five, 'A');
        $guardian = Guardian::factory()->create(['email' => 'pema@example.com']);
        $placed = appChildOf($guardian, 'Karma');
        appEnrol($section, $placed);
        $unplaced = appChildOf($guardian, 'Sonam');
        appEnrol($section, $unplaced, placed: false);
        // Not enrolled this year, and left this year: neither is a current child.
        appChildOf($guardian, 'Notenrolled');
        appEnrol($section, appChildOf($guardian, 'Leftearly'), status: EnrolmentStatus::Left);

        return ['placed' => $placed->id, 'unplaced' => $unplaced->id, 'section' => $section->id];
    });
    // The same person is a parent in school B too; B's child is not listed in A.
    inSchool($b, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        appEnrol(sectionIn($year, $five, 'B'), appChildOf(Guardian::factory()->create(['email' => 'pema@example.com']), 'Elsewhere'));
    });
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    $response = http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/children")->assertOk();

    $byId = apiRowsBy($response->json('data'));
    expect(array_keys($byId))->toEqualCanonicalizing([$ids['placed'], $ids['unplaced']])
        ->and($byId[$ids['placed']])->toMatchArray([
            'first_name' => 'Karma', 'last_name' => 'Wangmo', 'class' => 'V', 'section' => 'A', 'section_id' => $ids['section'],
        ])
        ->and(array_keys($byId[$ids['placed']]))->toBe(['id', 'first_name', 'last_name', 'admission_no', 'class', 'section', 'section_id'])
        ->and($byId[$ids['unplaced']])->toMatchArray(['class' => 'V', 'section' => null, 'section_id' => null])
        ->and($response->json('meta.next_cursor'))->toBeNull();
});

it('does not list a child whose link ended or another guardian\'s child', function (): void {
    [$a] = twoSchools();
    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $section = sectionIn($year, $five, 'A');
        $guardian = Guardian::factory()->create(['email' => 'pema@example.com']);
        appEnrol($section, appChildOf($guardian, 'Karma'));
        $ended = appChildOf($guardian, 'Ended');
        appEnrol($section, $ended);
        GuardianStudent::query()->where('student_id', $ended->id)->update(['ended_at' => now(), 'ended_by_user_id' => User::factory()->create()->id, 'end_reason' => 'Moved away']);
        appEnrol($section, appChildOf(Guardian::factory()->create(['email' => 'dorji@example.com']), 'Theirs'));
        // A student who has left is not a current child (S150, S176), even with this year's enrolment still active.
        appEnrol($section, appChildOf($guardian, 'Gone'))->student->forceFill(['status' => StudentStatus::Left])->save();
    });
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    expect(appChildNames($token, $a->id))->toBe(['Karma']);
});

it('pages children with next_cursor', function (): void {
    [$a] = twoSchools();
    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $section = sectionIn($year, $five, 'A');
        $guardian = Guardian::factory()->create(['email' => 'pema@example.com']);
        foreach (['One', 'Two', 'Three'] as $name) {
            appEnrol($section, appChildOf($guardian, $name));
        }
    });
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    $first = http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/children?limit=2")->assertOk();
    $cursor = $first->json('meta.next_cursor');
    expect($first->json('data'))->toHaveCount(2)->and($cursor)->toBeString();
    $cursor = is_string($cursor) ? $cursor : '';

    $second = http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/children?limit=2&cursor={$cursor}")->assertOk();
    expect($second->json('data'))->toHaveCount(1)->and($second->json('meta.next_cursor'))->toBeNull();

    $all = [...(array) $first->json('data.*.first_name'), ...(array) $second->json('data.*.first_name')];
    expect($all)->toEqualCanonicalizing(['One', 'Two', 'Three']);
});

it('lists a facilitator\'s current-year sections with student counts', function (): void {
    [$a] = twoSchools();
    $ids = inSchool($a, function (): array {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $staff = Staff::factory()->create(['email' => 'tashi@example.com']);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Facilitator]);
        $other = Staff::factory()->create();

        $mine = sectionIn($year, $five, 'A');
        $mine->forceFill(['class_facilitator_staff_id' => $staff->id])->save();
        appEnrol($mine, Student::factory()->create());
        appEnrol($mine, Student::factory()->create());
        // Left this year: no longer counted. Placed, then moved out: no longer counted.
        appEnrol($mine, Student::factory()->create(), status: EnrolmentStatus::Left);
        $moved = appEnrol($mine, Student::factory()->create());
        EnrolmentPlacement::query()->where('enrolment_id', $moved->id)->update(['ends_on' => '2026-05-01']);

        $empty = sectionIn($year, $five, 'B');
        $empty->forceFill(['class_facilitator_staff_id' => $staff->id])->save();

        // Not mine, void, or last year's: none is listed.
        sectionIn($year, $five, 'C')->forceFill(['class_facilitator_staff_id' => $other->id])->save();
        $void = sectionIn($year, $five, 'D');
        $void->forceFill(['class_facilitator_staff_id' => $staff->id, 'status' => SectionStatus::Void])->save();
        $lastYear = AcademicYear::factory()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15', 'status' => 'closed']);
        sectionIn($lastYear, $five, 'A')->forceFill(['class_facilitator_staff_id' => $staff->id])->save();

        return ['mine' => $mine->id, 'empty' => $empty->id];
    });
    $token = apiSignIn('tashi@example.com', (string) Str::uuid());

    $response = http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/my-sections")->assertOk();

    $byId = apiRowsBy($response->json('data'));
    expect(array_keys($byId))->toEqualCanonicalizing([$ids['mine'], $ids['empty']])
        ->and($byId[$ids['mine']])->toBe(['id' => $ids['mine'], 'class' => 'V', 'section' => 'A', 'academic_year' => '2026', 'student_count' => 2])
        ->and($byId[$ids['empty']]['student_count'])->toBe(0)
        ->and($response->json('meta'))->toBe(['next_cursor' => null]);
});

it('returns the student\'s own record', function (): void {
    [$a] = twoSchools();
    $ids = inSchool($a, function (): array {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $section = sectionIn($year, $five, 'A');
        $student = Student::factory()->create(['first_name' => 'Sonam', 'last_name' => 'Choden', 'email' => 'sonam@example.com', 'login_enabled' => true]);
        appEnrol($section, $student);

        return ['student' => $student->id, 'admission_no' => $student->admission_no];
    });
    $token = apiSignIn('sonam@example.com', (string) Str::uuid());

    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/student/me")
        ->assertOk()
        ->assertExactJson([
            'id' => $ids['student'], 'first_name' => 'Sonam', 'last_name' => 'Choden', 'admission_no' => $ids['admission_no'],
            'class' => 'V', 'section' => 'A',
        ]);
});

it('returns 403 school.forbidden problem+json for a school the user has no role in', function (): void {
    [$a, $b] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    foreach (['children', 'my-sections', 'student/me'] as $path) {
        http()->withToken($token)->getJson("/api/v1/schools/{$b->id}/{$path}")
            ->assertForbidden()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'school.forbidden');
    }

    // In its own school, a parent may not read the facilitator's or the student's endpoints.
    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/my-sections")->assertForbidden();
    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/student/me")->assertForbidden();
});
