<?php

declare(strict_types=1);

use App\Modules\People\Actions\AdmitStudent;
use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveQuestionnaire;
use App\Modules\People\Actions\UnlinkGuardian;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Admission;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Gender;
use App\Modules\People\GuardianRole;
use App\Modules\People\Livewire\Students\ChangeSection as ChangeSectionScreen;
use App\Modules\People\Livewire\Students\Create as StudentCreate;
use App\Modules\People\Livewire\Students\Edit as StudentEdit;
use App\Modules\People\Livewire\Students\Index as StudentIndex;
use App\Modules\People\Livewire\Students\Promote as PromoteScreen;
use App\Modules\People\Livewire\Students\Show as StudentShow;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentEmergencyContact;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\People\PromotionSkip;
use App\Modules\People\Questionnaires\Nps2027;
use App\Modules\People\StudentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\TableView;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

// The dates in these tests (joining on 2026-11-14, changing section on 2026-11-20, ...) are written for the day
// they were written: the clock is held there, noon in Thimphu, so they keep meaning the same as time passes.
beforeEach(function (): void {
    http()->travelTo(CarbonImmutable::parse('2026-11-14 12:00:00', 'Asia/Thimphu'));
});

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * In $school: a current 2026 year (the school's today, 14 November, falls in it) with V-A, V-B and VI-A.
 *
 * @return array{year: AcademicYear, five: SchoolClass, six: SchoolClass, va: Section, vb: Section, via: Section}
 */
function studentScreenSetup(School $school): array
{
    return inSchool($school, function (): array {
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);

        return [
            'year' => $year, 'five' => $five, 'six' => $six,
            'va' => sectionIn($year, $five, 'A'), 'vb' => sectionIn($year, $five, 'B'), 'via' => sectionIn($year, $six, 'A'),
        ];
    });
}

/**
 * The add form walked to Review: the student's name and number, then $parents (slot => fields), one emergency
 * contact and the section; each step passed with Next.
 *
 * @param  array<string, array<string, string>>  $parents
 * @param  array<string, mixed>  $student  extra student fields (camelCase)
 * @return Testable<StudentCreate>
 */
function studentScreenWalk(Section $section, array $parents = [], array $student = [], string $admissionNo = 'A-101'): Testable
{
    $form = Livewire::test(StudentCreate::class)
        ->set('details.firstName', 'Pema')->set('details.lastName', 'Dorji')->set('details.admissionNo', $admissionNo);
    foreach ($student as $field => $value) {
        $form->set('details.'.$field, $value);
    }
    $form->call('next')->assertSet('step', 1)->call('next')->assertSet('step', 2);

    foreach ($parents as $slot => $fields) {
        foreach ($fields as $field => $value) {
            $form->set("guardians.{$slot}.{$field}", $value);
        }
    }
    $form->call('next');

    return $form;
}

/**
 * After the parents step: address, emergency contact, section, questionnaire, to Review.
 *
 * @param  Testable<StudentCreate>  $form
 * @return Testable<StudentCreate>
 */
function studentScreenFinish(Testable $form, Section $section): Testable
{
    return $form->assertSet('step', 3)->call('next')
        ->set('emergencyContacts.0.name', 'Ugyen')->set('emergencyContacts.0.phone', '77 11 22 00')->call('next')
        ->set('section', $section->id)->set('joinedOn', '2026-11-14')->call('next')
        ->call('next')->assertSet('step', 7);
}

/**
 * @param  Testable<covariant Component>  $index
 * @return list<string> the listed students' "first last"
 */
function studentScreenNames(Testable $index): array
{
    $table = $index->viewData('table');

    return $table instanceof TableView ? array_map(fn ($row): string => $row instanceof Student ? $row->first_name.' '.$row->last_name : '', $table->rows) : [];
}

/** @return array{students: int, guardians: int, links: int, contacts: int, enrolments: int, audit: int} what $school holds */
function studentScreenCounts(School $school): array
{
    return inSchool($school, fn (): array => [
        'students' => Student::query()->count(),
        'guardians' => Guardian::query()->count(),
        'links' => GuardianStudent::query()->count(),
        'contacts' => StudentEmergencyContact::query()->count(),
        'enrolments' => Enrolment::query()->count(),
        'audit' => count(dbRows('select id from audit_events')),
    ]);
}

it('creates a student enrolled in a section with a guardian who can then sign in', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);

    $form = studentScreenWalk($s['va'], ['mother' => ['name' => 'Dechen Wangmo', 'phone' => '17 11 22 33', 'email' => 'dechen@example.com', 'occupation' => 'Nurse']]);
    $review = studentScreenFinish($form, $s['va'])->html();
    // Review lists the sections in the form's order: the parents, the emergency contact, then the class joined.
    $at = fn (string $text): int => strpos($review, $text) ?: throw new LogicException("[{$text}] is not on the review.");
    expect($at('Dechen Wangmo'))->toBeLessThan($at('Ugyen · 77 11 22 00'))
        ->and($at('Ugyen · 77 11 22 00'))->toBeLessThan($at('2026 · V · A'));
    $form->call('save');
    $form->assertHasNoErrors();

    $student = Student::query()->where('admission_no', 'A-101')->firstOrFail();
    $form->assertRedirect(route('people.students.show', ['school' => $a, 'student' => $student]));
    $mother = Guardian::query()->where('phone', '+97517112233')->firstOrFail();
    $link = GuardianStudent::query()->where('student_id', $student->id)->firstOrFail();
    $enrolment = Enrolment::query()->where('student_id', $student->id)->firstOrFail();
    expect($mother->name)->toBe('Dechen Wangmo')->and($mother->occupation)->toBe('Nurse')
        ->and($link->guardian_id)->toBe($mother->id)->and($link->role?->value)->toBe('mother')->and($link->is_primary)->toBeTrue()
        ->and($enrolment->class_id)->toBe($s['five']->id)->and($enrolment->joined_on->toDateString())->toBe('2026-11-14')
        ->and($enrolment->placements()->value('section_id'))->toBe($s['va']->id)
        ->and(StudentEmergencyContact::query()->where('student_id', $student->id)->pluck('phone')->all())->toBe(['+97577112200']);
    ActsInSchool::none();

    // The mother proves her number over the API and is bound to her record as a parent.
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
    apiSignIn('17112233', (string) Str::uuid());
    expect(collect(bindingsIn($a))->contains(fn (array $row): bool => $row['kind'] === 'guardian' && $row['subject_id'] === $mother->id && $row['matched_on'] === 'phone'))->toBeTrue();
});

it('reuses an existing guardian for a sibling, after asking (O8)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $sibling = inSchool($a, fn (): Student => Student::factory()->create(['first_name' => 'Elder', 'admission_no' => 'A-001']));
    $mother = inSchool($a, function () use ($sibling): Guardian {
        $mother = app(SaveGuardian::class)->handle(['name' => 'Dechen Wangmo', 'phone' => '17112233', 'email' => 'dechen@example.com']);
        app(LinkGuardian::class)->handle($mother, $sibling, true, GuardianRole::Mother);

        return $mother;
    });
    ActsInSchool::setupAdmin($a);

    // The same number, typed with another name: Next stops on the parents step and asks.
    $form = studentScreenWalk($s['va'], ['mother' => ['name' => 'D. Wangmo', 'phone' => '+975 17112233']]);
    $form->assertSet('step', 2)->assertSee(__('people.students.reuse_confirm', ['name' => 'Dechen Wangmo']));

    // Not the same person: nothing is linked and the step stays.
    $form->call('cancelReuse')->assertDontSee(__('people.students.reuse_confirm', ['name' => 'Dechen Wangmo']))->assertSet('step', 2);

    // Asked again and agreed: on to the address.
    $form->call('next')->call('confirmReuse')->assertSet('step', 3);
    studentScreenFinish($form, $s['va'])->call('save');
    $form->assertHasNoErrors();

    $student = Student::query()->where('admission_no', 'A-101')->firstOrFail();
    expect(Guardian::query()->count())->toBe(1)
        ->and(GuardianStudent::query()->where('guardian_id', $mother->id)->pluck('student_id')->sort()->values()->all())->toBe(collect([$sibling->id, $student->id])->sort()->values()->all())
        // The school's record keeps its name.
        ->and($mother->fresh()?->name)->toBe('Dechen Wangmo');
});

it('asks again at save when a guardian matched only after the check, and links no one unasked (O8)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);

    $form = studentScreenWalk($s['va'], ['father' => ['name' => 'Karma', 'phone' => '17445566', 'email' => 'karma@example.com']]);
    studentScreenFinish($form, $s['va']);
    // Someone else adds a guardian with this number before the save.
    Guardian::factory()->create(['name' => 'Karma Tenzin', 'phone' => '+97517445566']);
    $before = studentScreenCounts($a);

    $form->call('save')->assertSet('step', 2)->assertSee(__('people.students.reuse_confirm', ['name' => 'Karma Tenzin']));
    expect(studentScreenCounts($a))->toBe($before);

    // Agreed on the parents step, which then moves on; the steps already checked stay open to jump back to.
    $form->call('confirmReuse')->assertSet('step', 3)->call('goToStep', 7)->call('save');

    $form->assertHasNoErrors();
    expect(GuardianStudent::query()->count())->toBe(1);
});

it('needs an email for every guardian on the add form, and gives no login until one is proven', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);

    // Every parent has an email (A4): the parents step stops on the email, in words.
    $form = studentScreenWalk($s['va'], ['father' => ['name' => 'Tshering Dorji', 'occupation' => 'Farmer']]);
    $form->assertSet('step', 2)->assertHasErrors(['guardians.father.email']);
    expect(livewireErrors($form)->first('guardians.father.email'))->toBe(__('people.guardian.email_required'));

    $form->set('guardians.father.email', 'tshering@example.com')->call('next');
    studentScreenFinish($form, $s['va'])->call('save')->assertHasNoErrors();

    $father = Guardian::query()->where('name', 'Tshering Dorji')->firstOrFail();
    expect($father->phone)->toBeNull()->and($father->email)->toBe('tshering@example.com')
        ->and(collect(bindingsIn($a))->contains(fn (array $row): bool => $row['subject_id'] === $father->id))->toBeFalse();
});

it('gives a student their own login only with a contact', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);

    $form = Livewire::test(StudentCreate::class)
        ->set('details.firstName', 'Pema')->set('details.lastName', 'Dorji')->set('details.admissionNo', 'A-101')
        ->set('details.loginEnabled', true)->call('next');
    $form->assertSet('step', 0);

    $form->assertHasErrors(['details.loginEnabled']);
    expect(livewireErrors($form)->first('details.loginEnabled'))->toBe(__('people.student.login_needs_contact'));

    $form->set('details.email', 'pema@example.com')->call('next')->assertSet('step', 1)->call('next')->call('next');
    studentScreenFinish($form, $s['va'])->call('save')->assertHasNoErrors();

    expect(Student::query()->where('admission_no', 'A-101')->value('login_enabled'))->toBeTrue();
});

it('shows a guardian contact mismatch under the guardian phone', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    inSchool($a, function (): void {
        Guardian::factory()->create(['phone' => '+97517111111']);
        Guardian::factory()->create(['email' => 'other@example.com']);
    });
    ActsInSchool::setupAdmin($a);

    $form = studentScreenWalk($s['va'], ['father' => ['name' => 'Karma', 'phone' => '17111111', 'email' => 'other@example.com']]);
    $form->assertSet('step', 2)->assertSee(__('people.guardian.contact_mismatch'));
    $form->assertHasErrors(['guardians.father.phone']);
    expect(livewireErrors($form)->first('guardians.father.phone'))->toBe(__('people.guardian.contact_mismatch'));
});

it('validates each step before moving on and saves nothing until Review and save', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    inSchool($a, fn () => Student::factory()->create(['admission_no' => 'TAKEN']));
    ActsInSchool::setupAdmin($a);
    $before = studentScreenCounts($a);

    // Step 1: the required fields, then the Action's own uniqueness rule (a read the check runs, then rolls back).
    $form = Livewire::test(StudentCreate::class)->call('next')->assertSet('step', 0);

    $form->assertHasErrors(['details.firstName']);
    $form->set('details.firstName', 'Pema')->set('details.lastName', 'Dorji')->set('details.admissionNo', 'TAKEN')->call('next')
        ->assertSet('step', 0)->assertHasErrors(['details.admissionNo']);
    $form->set('details.admissionNo', 'A-101')->set('details.email', 'not an email')->call('next')->assertHasErrors(['details.email']);
    $form->set('details.email', '')->call('next')->assertSet('step', 1)->assertHasNoErrors();

    // Back keeps what was typed; a jump ahead past what was checked is refused.
    $form->call('back')->assertSet('step', 0)->assertSet('details.admissionNo', 'A-101')->call('goToStep', 5)->assertSet('step', 0);
    $form->call('next')->set('details.previousGrade', str_repeat('x', 256))->call('next')->assertSet('step', 1)->assertHasErrors(['details.previousGrade']);
    $form->set('details.previousGrade', 'PP')->call('next')->assertSet('step', 2);

    // Parents: a slot with a phone but no name is refused; a blank slot is skipped.
    $form->set('guardians.mother.phone', '17112233')->call('next')->assertSet('step', 2)->assertHasErrors(['guardians.mother.name']);
    $form->set('guardians.mother.name', 'Dechen')->call('next')->assertSet('step', 2)->assertHasErrors(['guardians.mother.email']);
    $form->set('guardians.mother.email', 'dechen@example.com')->call('next')->assertSet('step', 3);

    $form->set('details.presentDzongkhag', 'atlantis')->call('next')->assertSet('step', 3)->assertHasErrors(['details.presentDzongkhag']);
    $form->set('details.presentDzongkhag', 'thimphu')->call('next')->assertSet('step', 4);

    // Emergency contacts: at least one at admission, and each well formed.
    $form->call('next')->assertSet('step', 4);
    $form->assertHasErrors(['emergencyContacts']);
    expect(livewireErrors($form)->first('emergencyContacts'))->toBe(__('people.emergency_contact.required'));
    $form->set('emergencyContacts.0.name', 'Ugyen')->set('emergencyContacts.0.phone', '12345')->call('next')->assertSet('step', 4)->assertHasErrors(['emergencyContacts.0.phone']);
    $form->set('emergencyContacts.0.phone', '77112200')->call('next')->assertSet('step', 5);

    // Class and office use: a section is required, and the date must be in its year (EnrolStudent's rule).
    $form->call('next')->assertSet('step', 5)->assertHasErrors(['section']);
    $form->set('section', $s['va']->id)->set('joinedOn', '2027-03-01')->call('next')->assertSet('step', 5)->assertHasErrors(['joinedOn']);
    expect(livewireErrors($form)->first('joinedOn'))->toBe(__('people.enrolment.date_outside_year'));
    $form->set('joinedOn', '2026-11-14')->call('next')->assertSet('step', 6)->call('next')->assertSet('step', 7);

    // Every check ran the Actions and kept nothing: no student, guardian, link, contact, enrolment or audit row.
    expect(studentScreenCounts($a))->toBe($before);

    $form->call('save')->assertHasNoErrors();
    expect(studentScreenCounts($a)['students'])->toBe($before['students'] + 1);
});

it('saves the whole student, guardians, emergency contact, enrolment and questionnaire in one transaction, and rolls all of it back if one part is refused', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);
    $admission = fn (string $no, Section $section, string $on): Admission => new Admission(
        student: ['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => $no],
        guardians: ['father' => ['name' => 'Karma', 'phone' => '17445566', 'email' => 'karma@example.com'], 'guardian' => ['name' => 'Aunt Sonam', 'email' => 'aunt.sonam@example.com', 'relationship' => 'Aunt']],
        primary: 'father',
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true,
        section: $section,
        joinedOn: $on,
        answers: ['learning_goals' => ['goals' => 'Reading'], 'allergies' => ['details' => 'Peanuts']],
    );

    $student = app(AdmitStudent::class)->handle($admission('A-101', $s['va'], '2026-11-14'));
    $response = StudentQuestionnaire::query()->where('student_id', $student->id)->firstOrFail();
    expect($response->definition)->toBe(Nps2027::KEY)
        ->and($student->fresh()?->hasAllergyNote())->toBeTrue()
        ->and(GuardianStudent::query()->where('student_id', $student->id)->where('role', 'guardian')->value('relationship'))->toBe('Aunt')
        ->and(Enrolment::query()->where('student_id', $student->id)->count())->toBe(1);

    // The last part refused (the date outside the year): the student, guardians, contacts, answers and audit rows
    // written before it are all rolled back.
    $before = studentScreenCounts($a);
    $questionnaires = StudentQuestionnaire::query()->count();
    expect(refusedWith(fn () => app(AdmitStudent::class)->handle(new Admission(
        student: ['first_name' => 'Tashi', 'last_name' => 'Dema', 'admission_no' => 'A-102'],
        guardians: ['mother' => ['name' => 'New Mother', 'phone' => '17000999', 'email' => 'new.mother@example.com']],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true,
        section: $s['va'],
        joinedOn: '2027-01-05',
        answers: ['learning_goals' => ['goals' => 'Writing']],
    ))))->toBe('enrolment.joined_on|people.enrolment.date_outside_year')
        ->and(studentScreenCounts($a))->toBe($before)
        ->and(StudentQuestionnaire::query()->count())->toBe($questionnaires);

    // A refused questionnaire answer, last of all, rolls back the enrolment too.
    expect(refusedWith(fn () => app(AdmitStudent::class)->handle(new Admission(
        student: ['first_name' => 'Tashi', 'last_name' => 'Dema', 'admission_no' => 'A-102'],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true,
        section: $s['vb'],
        joinedOn: '2026-11-14',
        answers: ['learning_goals' => ['goals' => str_repeat('x', 2001)]],
    ))))->toStartWith('questionnaire.learning_goals.goals|')
        ->and(studentScreenCounts($a))->toBe($before);

    // From the screen: a refusal at Review and save opens the step of its field, with nothing kept.
    $form = studentScreenFinish(studentScreenWalk($s['va'], admissionNo: 'A-200'), $s['va']);
    inSchool($a, fn () => Student::factory()->create(['admission_no' => 'A-101-SCREEN']));
    $form->set('details.admissionNo', 'A-101-SCREEN')->call('save')->assertSet('step', 0);
    $form->assertHasErrors(['details.admissionNo']);
    expect(Student::query()->where('first_name', 'Pema')->count())->toBe(1);
});

it('edits a student by tabs, each saved on its own', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);
    $student = app(AdmitStudent::class)->handle(new Admission(
        student: ['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => 'A-101'],
        guardians: ['mother' => ['name' => 'Dechen', 'phone' => '17112233', 'email' => 'dechen@example.com']],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true, section: $s['va'], joinedOn: '2026-11-14',
    ));

    $form = Livewire::test(StudentEdit::class, ['student' => $student])
        ->assertSet('details.firstName', 'Pema')->assertSet('guardians.mother.phone', '+97517112233')
        ->set('details.firstName', 'Pema Choden')->call('save');
    $form->assertHasNoErrors();
    // The form stays (fix I1): no redirect, the saved message on the page.
    $form->assertSee(__('people.students.saved', ['name' => 'Pema Choden Dorji']));
    $form->assertNoRedirect();
    expect($student->fresh()?->first_name)->toBe('Pema Choden');

    // Parents: the mother in her slot is updated, a father is added (and is now the main contact).
    $form = Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'parents')
        ->set('guardians.mother.occupation', 'Nurse')->set('guardians.father.name', 'Karma')->set('guardians.father.email', 'karma@example.com')->set('primaryGuardian', 'father')
        ->call('save');
    $form->assertHasNoErrors();
    expect(Guardian::query()->where('name', 'Dechen')->value('occupation'))->toBe('Nurse')
        ->and(GuardianStudent::query()->where('student_id', $student->id)->where('is_primary', true)->first()?->role?->value)->toBe('father');

    // The questionnaire tab saves its answers; saving it blank keeps nothing and does not say it saved (M3).
    $questionnaire = Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'questionnaire')
        ->assertDontSee(__('people.students.questionnaire_later'))->assertSee(__('ui.form.save'))->call('save');
    $questionnaire->assertHasNoErrors();
    expect(session('status'))->toBe(__('people.students.questionnaire_unchanged'))
        ->and(StudentQuestionnaire::query()->where('student_id', $student->id)->exists())->toBeFalse();

    // Emergency contacts: the set is replaced.
    Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'emergency')
        ->set('emergencyContacts.0.name', 'Ugyen Wangdi')->call('addEmergencyContact')
        ->set('emergencyContacts.1.name', 'Sonam')->set('emergencyContacts.1.phone', '17223344')
        ->call('save')->assertHasNoErrors();
    expect(StudentEmergencyContact::query()->where('student_id', $student->id)->orderBy('id')->pluck('name')->all())->toBe(['Ugyen Wangdi', 'Sonam']);

    // A refusal shows under the field of the open tab, and saves nothing.
    Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'address')
        ->set('details.presentDzongkhag', 'atlantis')->call('save')->assertSet('tab', 'address')->assertHasErrors(['details.presentDzongkhag']);
});

it('lets a facilitator view but not edit students', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    $student = inSchool($a, function () use ($s): Student {
        $student = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji', 'cid' => '11501001234']);
        app(EnrolStudent::class)->handle($student, $s['va'], CarbonImmutable::parse('2026-03-01'));

        return $student;
    });
    http()->actingAs($facilitator, 'web');

    http()->get("/s/{$a->slug}/students")->assertOk()->assertSee('Pema Dorji')
        ->assertDontSee(__('people.students.add'))
        ->assertDontSee("/students/{$student->id}/edit");
    http()->get("/s/{$a->slug}/students/{$student->id}")->assertOk()->assertSee('Pema Dorji')
        ->assertDontSee(__('people.students.edit_button'))
        // The CID is for those who may edit the student.
        ->assertDontSee('11501001234');
    http()->get("/s/{$a->slug}/students/create")->assertForbidden();
    http()->get("/s/{$a->slug}/students/{$student->id}/edit")->assertForbidden();

    ActsInSchool::signedIn($a, $facilitator);
    Livewire::test(StudentCreate::class)->assertForbidden();
    Livewire::test(StudentEdit::class, ['student' => $student])->assertForbidden();
});

it('links the student page to each switched-on module\'s page the viewer may use, from the manifests', function (): void {
    [$a] = twoSchools();
    studentScreenSetup($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    $student = inSchool($a, fn (): Student => Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji']));
    $fees = "/s/{$a->slug}/fees/students/{$student->id}";

    // Fees never started here: no module link, for anyone (People knows no module by name: the manifests'
    // studentLinks say what to link).
    http()->actingAs($principal, 'web')->get("/s/{$a->slug}/students/{$student->id}")->assertOk()->assertDontSee($fees);

    // Fees on: the principal (fees.status.view) gets the link; a facilitator (no fee permission, D33) does not.
    inSchool($a, function (): void {
        SchoolModule::query()->create(['module_key' => 'ledger', 'enabled_at' => now()]);
        SchoolModule::query()->create(['module_key' => 'fees', 'enabled_at' => now()]);
    });
    http()->actingAs($principal, 'web')->get("/s/{$a->slug}/students/{$student->id}")->assertOk()->assertSee($fees);
    http()->actingAs($facilitator, 'web')->get("/s/{$a->slug}/students/{$student->id}")->assertOk()->assertDontSee($fees);
});

it('returns no other school\'s students from list search', function (): void {
    [$a, $b] = twoSchools();
    $sa = studentScreenSetup($a);
    $sb = studentScreenSetup($b);
    foreach ([[$a, $sa, 'Karma Here'], [$b, $sb, 'Karma Elsewhere']] as [$school, $s, $name]) {
        inSchool($school, function () use ($s, $name): void {
            [$first, $last] = explode(' ', $name);
            app(EnrolStudent::class)->handle(Student::factory()->create(['first_name' => $first, 'last_name' => $last, 'admission_no' => 'K-1']), $s['va'], CarbonImmutable::parse('2026-03-01'));
        });
    }
    ActsInSchool::setupAdmin($a);

    $index = Livewire::test(StudentIndex::class);
    foreach (['karma', 'elsewhere', 'K-1'] as $term) {
        $index->set('search', $term);
        expect(studentScreenNames($index))->toBe($term === 'elsewhere' ? [] : ['Karma Here']);
    }
    // Another school's year id in the URL falls back to this school's current year.
    expect(Livewire::withQueryParams(['year' => $sb['year']->id])->test(StudentIndex::class)->get('year'))->toBe($sa['year']->id);
});

it('lists a year\'s students by class, filters by class and section, and pages through ties (M9)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    inSchool($a, function () use ($s): void {
        foreach (range(1, 14) as $n) {
            app(EnrolStudent::class)->handle(Student::factory()->create(['first_name' => sprintf('Six%02d', $n), 'last_name' => 'X']), $s['via'], CarbonImmutable::parse('2026-03-01'));
            app(EnrolStudent::class)->handle(Student::factory()->create(['first_name' => sprintf('Five%02d', $n), 'last_name' => 'X']), $n % 2 === 0 ? $s['vb'] : $s['va'], CarbonImmutable::parse('2026-03-01'));
        }
        // Not enrolled in the year: not listed under it.
        Student::factory()->create(['first_name' => 'Nowhere']);
    });
    ActsInSchool::setupAdmin($a);

    $expected = [...array_map(fn (int $n): string => sprintf('Five%02d X', $n), range(1, 14)), ...array_map(fn (int $n): string => sprintf('Six%02d X', $n), range(1, 14))];
    $index = Livewire::test(StudentIndex::class);
    expect(studentScreenNames($index))->toBe(array_slice($expected, 0, 25));
    $table = $index->viewData('table');
    $index->call('goToCursor', $table instanceof TableView ? $table->nextCursor : null);
    expect(studentScreenNames($index))->toBe(array_slice($expected, 25));

    $index->call('goToCursor', null)->set('filterValues', ['class' => $s['six']->id]);
    expect(studentScreenNames($index))->toHaveCount(14);
    $index->set('filterValues', ['section' => $s['vb']->id]);
    expect(studentScreenNames($index))->toBe(array_map(fn (int $n): string => sprintf('Five%02d X', $n), [2, 4, 6, 8, 10, 12, 14]));
    // The section column shows today's section.
    expect($index->html())->toContain('Five02 X');
});

it('never renders login status for a guardian or student', function (): void {
    [$a, $b] = twoSchools();
    $s = studentScreenSetup($a);
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    // known@example.com and mother-known@example.com sign in already (staff at school B); the nobody ones never have.
    ActsInSchool::userWithRole($b, Role::Facilitator, 'known@example.com');
    ActsInSchool::userWithRole($b, Role::Facilitator, 'mother-known@example.com');

    $render = function (string $email, string $no) use ($a, $s, $admin): array {
        $student = inSchool($a, function () use ($email, $no, $s): Student {
            $student = app(AdmitStudent::class)->handle(new Admission(
                student: ['first_name' => 'Same', 'last_name' => 'Name', 'admission_no' => $no, 'email' => $email, 'login_enabled' => true],
                guardians: ['mother' => ['name' => 'Same Mother', 'email' => 'mother-'.$email]],
                emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
                enrolment: true, section: $s['va'], joinedOn: '2026-11-14',
            ));

            return $student;
        });
        $guardian = inSchool($a, fn (): string => GuardianStudent::query()->where('student_id', $student->id)->firstOrFail()->guardian_id);
        http()->actingAs($admin, 'web');
        $replace = [$student->id => 'STUDENT', $guardian => 'GUARDIAN', 'mother-'.$email => 'MOTHER_EMAIL', $email => 'EMAIL', $no => 'NO'];
        $pages = [];
        foreach (['', '/edit', '/edit?tab=parents'] as $suffix) {
            // The page's own content: Livewire adds its styles to the first page a test process renders only.
            $page = (string) http()->get("/s/{$a->slug}/students/{$student->id}{$suffix}")->assertOk()->getContent();
            $pages[] = normalisedPage(Str::between($page, '<main', '</main>'), $replace);
        }
        $list = (string) http()->get("/s/{$a->slug}/students?search=".urlencode($no))->assertOk()->getContent();
        $pages[] = normalisedPage(tableRowOf($list, $student->id), $replace);

        return $pages;
    };

    $known = $render('known@example.com', 'KN-1');
    $unknown = $render('nobody@example.com', 'UN-1');

    // Positive controls: the known emails really are bound in school A, to the new student and to the mother.
    $kinds = array_values(array_filter(array_column(bindingsIn($a), 'kind'), fn (string $kind): bool => $kind !== 'staff'));
    sort($kinds);
    expect($kinds)->toBe(['guardian', 'student'])
        ->and($known[3])->toContain('STUDENT');
    expect($known)->toBe($unknown);
});

it('shows the allergy badge to every staff viewer but the details only to those who may see health information', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $classFacilitator = ActsInSchool::userWithRole($a, Role::Facilitator, 'va.cf@example.com');
    // A facilitator who class-facilitates no section of these students (a subject facilitator).
    $subjectFacilitator = ActsInSchool::userWithRole($a, Role::Facilitator, 'subject@example.com');
    $cf = ActsInSchool::staffOf($a, 'va.cf@example.com');
    [$inA, $inB, $noNote] = inSchool($a, function () use ($s, $cf): array {
        $s['va']->fill(['class_facilitator_staff_id' => $cf->id])->save();
        $students = [];
        foreach (['va' => 'Allergic Ina', 'vb' => 'Allergic Inb'] as $section => $name) {
            [$first, $last] = explode(' ', $name);
            $student = Student::factory()->create(['first_name' => $first, 'last_name' => $last]);
            app(EnrolStudent::class)->handle($student, $s[$section], CarbonImmutable::parse('2026-03-01'));
            app(SaveQuestionnaire::class)->handle($student, Nps2027::KEY, ['allergies' => ['details' => 'Peanuts']]);
            $students[] = $student;
        }
        // Negative control: answers, but no allergy noted.
        $plain = Student::factory()->create(['first_name' => 'Plain', 'last_name' => 'Ina']);
        app(EnrolStudent::class)->handle($plain, $s['va'], CarbonImmutable::parse('2026-03-01'));
        app(SaveQuestionnaire::class)->handle($plain, Nps2027::KEY, ['learning_goals' => ['goals' => 'Reading']]);
        $students[] = $plain;

        return $students;
    });

    $badges = function (User $user) use ($a, $inA, $inB, $noNote): array {
        ActsInSchool::signedIn($a, $user);
        // The badge reads the student's own flag: no question of who class-facilitates what.
        $facilitatorQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$facilitatorQueries): void {
            if (str_contains($query->sql, 'class_facilitator_staff_id')) {
                $facilitatorQueries++;
            }
        });
        $html = Livewire::test(StudentIndex::class)->html();
        $shown = [];
        foreach (['A' => $inA, 'B' => $inB, 'none' => $noNote] as $key => $student) {
            $shown[$key] = str_contains(tableRowOf($html, $student->id), __('people.students.allergy'));
        }
        ActsInSchool::none();

        return [$shown, $facilitatorQueries];
    };

    foreach ([$admin, $principal, $classFacilitator, $subjectFacilitator] as $viewer) {
        expect($badges($viewer))->toBe([['A' => true, 'B' => true, 'none' => false], 0]);
    }

    // The student page says the same, to the subject facilitator too; and not for a student with no note.
    http()->actingAs($subjectFacilitator, 'web')->get("/s/{$a->slug}/students/{$inA->id}")->assertOk()->assertSee(__('people.students.allergy'))->assertDontSee('Peanuts');
    http()->actingAs($subjectFacilitator, 'web')->get("/s/{$a->slug}/students/{$noNote->id}")->assertOk()->assertDontSee(__('people.students.allergy'));

    // The details stay O21's: the subject facilitator may not open them, and nothing is read; the class
    // facilitator may, audited.
    $healthViews = fn (): int => count(array_filter(auditTextIn($a, $inA->id), fn (string $row): bool => str_starts_with($row, HealthAccess::VIEWED.' ')));
    ActsInSchool::signedIn($a, $subjectFacilitator);
    Livewire::test(StudentShow::class, ['student' => $inA])->set('tab', 'questionnaire')->call('openHealth')->assertForbidden();
    ActsInSchool::none();
    expect($healthViews())->toBe(0);
    ActsInSchool::signedIn($a, $classFacilitator);
    Livewire::test(StudentShow::class, ['student' => $inA])->set('tab', 'questionnaire')->call('openHealth')->assertSee('Peanuts');
    ActsInSchool::none();
    expect($healthViews())->toBe(1);
});

it('asks before linking an existing guardian on the edit form\'s parents tab too (O8)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);
    $student = app(AdmitStudent::class)->handle(new Admission(
        student: ['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => 'A-101'],
        guardians: ['mother' => ['name' => 'Dechen', 'phone' => '17112233', 'email' => 'dechen@example.com']],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true, section: $s['va'], joinedOn: '2026-11-14',
    ));
    $known = Guardian::factory()->create(['name' => 'Karma Tenzin', 'phone' => '+97517445566', 'email' => 'karma.tenzin@example.com']);
    $before = studentScreenCounts($a);

    // The father's slot is empty; the number typed is a guardian the school has. Saving asks, and links no one.
    $form = Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'parents')
        ->set('guardians.father.name', 'Karma T.')->set('guardians.father.phone', '17445566')->call('save')
        ->assertSee(__('people.students.reuse_confirm', ['name' => 'Karma Tenzin']));
    $form->assertNoRedirect();
    expect(studentScreenCounts($a))->toBe($before);

    // Agreed: that guardian, and no new one, is now the father.
    $form->call('confirmReuse');
    $form->assertHasNoErrors();
    expect(GuardianStudent::query()->where('student_id', $student->id)->where('role', 'father')->value('guardian_id'))->toBe($known->id)
        ->and(Guardian::query()->count())->toBe($before['guardians']);
});

it('has a label for every field, slot, choice and status the student screens name by key', function (): void {
    $reflection = new ReflectionClass(StudentCreate::class);
    /** @return list<string> the strings a constant of the form holds, at any depth */
    $leaves = function (string $constant) use ($reflection): array {
        $found = [];
        $value = $reflection->getConstant($constant);
        if (is_array($value)) {
            array_walk_recursive($value, function (mixed $leaf) use (&$found): void {
                if (is_string($leaf)) {
                    $found[] = $leaf;
                }
            });
        }

        return $found;
    };
    $keys = [
        ...array_map(fn (string $field): string => 'people.students.field.'.$field, $leaves('STUDENT_FIELDS')),
        ...array_map(fn (string $field): string => 'people.students.guardian.'.$field, $leaves('GUARDIAN_FIELDS')),
        ...$leaves('SECTION_LABELS'),
    ];
    expect(count($keys))->toBeGreaterThan(30);
    foreach (GuardianRole::cases() as $role) {
        $keys[] = 'people.students.slot.'.$role->value;
    }
    foreach (Gender::cases() as $gender) {
        $keys[] = 'people.students.gender.'.$gender->value;
    }
    foreach (StudentStatus::cases() as $status) {
        $keys[] = 'people.students.status.'.$status->value;
    }
    foreach (EnrolmentStatus::cases() as $status) {
        $keys[] = 'people.students.enrolment_status.'.$status->value;
    }

    expect(array_values(array_filter($keys, fn (string $key): bool => __($key) === $key)))->toBe([]);
});

it('refuses one contact given for two parents of the same student, on the add form and the edit form (fix I1)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);
    $before = studentScreenCounts($a);

    // Add form: Father and Mother with the same number. No question about a parent the school does not have.
    $form = studentScreenWalk($s['va'], ['father' => ['name' => 'Karma', 'phone' => '17445566', 'email' => 'karma@example.com'], 'mother' => ['name' => 'Dechen', 'phone' => '+975 17445566']]);
    $form->assertSet('step', 2)->assertSet('reuseQuestion', null);
    $form->assertHasErrors(['guardians.mother.phone']);
    expect(livewireErrors($form)->first('guardians.mother.phone'))->toBe(__('people.guardian.same_as_other_slot'))
        ->and(studentScreenCounts($a))->toBe($before);

    // Corrected, the form moves on.
    $form->set('guardians.mother.phone', '17112233')->set('guardians.mother.email', 'dechen@example.com')->call('next')->assertSet('step', 3);

    // Edit form: the student's father is linked; the same email typed for the mother is refused, and the
    // father's link keeps its slot.
    $student = app(AdmitStudent::class)->handle(new Admission(
        student: ['first_name' => 'Tashi', 'last_name' => 'Dema', 'admission_no' => 'A-300'],
        guardians: ['father' => ['name' => 'Sonam', 'email' => 'sonam@example.com']],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true, section: $s['va'], joinedOn: '2026-11-14',
    ));
    $edit = Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'parents')
        ->set('guardians.mother.name', 'Sonam again')->set('guardians.mother.email', 'Sonam@Example.com')->call('save')
        ->assertSet('reuseQuestion', null);
    $edit->assertHasErrors(['guardians.mother.email']);
    $edit->assertNoRedirect();
    expect(GuardianStudent::query()->where('student_id', $student->id)->get()->map(fn (GuardianStudent $link): ?string => $link->role?->value)->all())->toBe(['father']);
});

it('offers every year\'s sections but a closed year\'s on the add form, labelled by year, and admits into an upcoming one (O24, fix N1)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    [$upcoming, $past, $closed] = inSchool($a, function () use ($s): array {
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        // Not closed and not current, already started (never made current): still offered, as a year that has
        // begun before the admin switches it to current is.
        $over = AcademicYear::factory()->create(['name' => '2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
        $shut = AcademicYear::factory()->closed()->create(['name' => '2024', 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31']);

        return array_map(fn (AcademicYear $year): Section => Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $s['five']->id, 'name' => 'Y'.$year->name]), [$next, $over, $shut]);
    });
    ActsInSchool::setupAdmin($a);

    $form = studentScreenWalk($s['va'])->call('next')
        ->set('emergencyContacts.0.name', 'Ugyen')->set('emergencyContacts.0.phone', '77112200')->call('next')->assertSet('step', 5);
    $sections = $form->viewData('sections');
    // The current year's first, then the others that are not closed, by year; each labelled with its year.
    expect(is_array($sections) ? $sections : [])->toBe([
        $s['va']->id => '2026 · V · A', $s['vb']->id => '2026 · V · B', $s['via']->id => '2026 · VI · A',
        $past->id => '2025 · V · Y2025', $upcoming->id => '2027 · V · Y2027',
    ]);

    // A closed year's section, forged, is refused and enrols nobody.
    $form->set('section', $closed->id)->set('joinedOn', '2024-06-01')->call('next')->assertSet('step', 5);
    expect(livewireErrors($form)->first('section'))->toBe(__('people.admission.section_required'));

    // The year not switched to current takes a date within it.
    $form->set('section', $past->id)->set('joinedOn', '2025-06-01')->call('next')->assertSet('step', 6);
    $form->assertHasNoErrors();
    $form->call('back');

    // Choosing the upcoming year's section moves the date to the start of that year, and says so (pilot browser test,
    // minor 25: never silently); typing a date clears the note.
    $form->set('section', $upcoming->id)->assertSet('joinedOn', '2027-01-01')
        ->assertSee(__('people.students.joined_on_moved', ['date' => '1 Jan 2027']))->assertSee('The date joined was moved to 1 Jan 2027, inside the section\'s year.');
    $form->set('joinedOn', '2027-01-04')->assertDontSee('The date joined was moved')->set('joinedOn', '2027-01-01');
    // A date outside the chosen section's year is refused under the date.
    $form->set('joinedOn', '2026-11-14')->call('next')->assertSet('step', 5);
    expect(livewireErrors($form)->first('joinedOn'))->toBe(__('people.enrolment.date_outside_year'));
    $form->set('joinedOn', '2027-02-01')->call('next')->assertSet('step', 6)->call('next')->assertSet('step', 7)
        ->call('save')->assertHasNoErrors();

    $enrolment = Enrolment::query()->with('placements')->sole();
    expect($enrolment->academic_year_id)->toBe($upcoming->academic_year_id)
        ->and($enrolment->joined_on->toDateString())->toBe('2027-02-01')
        ->and($enrolment->placements->sole()->section_id)->toBe($upcoming->id);
});

it('refuses an admission date outside the chosen section\'s year, current or upcoming, in the Action and its dry run (O24)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);
    $upcoming = inSchool($a, function () use ($s): Section {
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);

        return Section::factory()->create(['academic_year_id' => $next->id, 'class_id' => $s['five']->id, 'name' => 'A']);
    });
    $admission = fn (Section $section, string $on, string $no = 'A-201'): Admission => new Admission(
        student: ['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => $no],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true,
        section: $section,
        joinedOn: $on,
    );
    $refusal = 'enrolment.joined_on|people.enrolment.date_outside_year';

    foreach ([[$s['va'], '2027-01-05'], [$s['va'], '2025-12-31'], [$upcoming, '2026-11-14'], [$upcoming, '2028-01-01']] as [$section, $on]) {
        expect(refusedWith(fn () => app(AdmitStudent::class)->check($admission($section, $on))))->toBe($refusal)
            ->and(refusedWith(fn () => app(AdmitStudent::class)->handle($admission($section, $on))))->toBe($refusal);
    }
    expect(Student::query()->count())->toBe(0);

    $student = app(AdmitStudent::class)->handle($admission($upcoming, '2027-01-01'));
    expect(Enrolment::query()->where('student_id', $student->id)->sole()->academic_year_id)->toBe($upcoming->academic_year_id);
});

it('lists the students not enrolled in the year, and no other school\'s (fix I4)', function (): void {
    [$a, $b] = twoSchools();
    $s = studentScreenSetup($a);
    inSchool($a, function () use ($s): void {
        app(EnrolStudent::class)->handle(Student::factory()->create(['first_name' => 'Enrolled', 'last_name' => 'One', 'admission_no' => 'N-1']), $s['va'], CarbonImmutable::parse('2026-03-01'));
        $voided = Student::factory()->create(['first_name' => 'Voided', 'last_name' => 'Only', 'admission_no' => 'N-2']);
        app(VoidEnrolment::class)->handle(app(EnrolStudent::class)->handle($voided, $s['vb'], CarbonImmutable::parse('2026-03-01')));
        Student::factory()->create(['first_name' => 'Never', 'last_name' => 'Enrolled', 'admission_no' => 'N-3']);
    });
    inSchool($b, fn () => Student::factory()->create(['first_name' => 'Elsewhere', 'last_name' => 'Unenrolled']));
    ActsInSchool::setupAdmin($a);

    $index = Livewire::test(StudentIndex::class);
    expect(studentScreenNames($index))->toBe(['Enrolled One']);

    $index->set('enrolment', 'none');
    expect(studentScreenNames($index))->toBe(['Voided Only', 'Never Enrolled']);
    // No class or section to show, sort or filter on.
    $table = $index->viewData('table');
    $keys = $table instanceof TableView ? array_map(fn ($column): string => $column->key, $table->columns) : [];
    $filters = $table instanceof TableView ? array_map(fn ($filter): string => $filter->key, $table->filters) : [];
    expect(array_intersect($keys, ['class', 'section']))->toBe([])
        ->and($filters)->toBe([]);
    $index->call('sortBy', 'class');
    expect(studentScreenNames($index))->toBe(['Voided Only', 'Never Enrolled']);

    // Search still applies, and finds nobody from school B.
    $index->set('search', 'elsewhere');
    expect(studentScreenNames($index))->toBe([]);

    // A shared link keeps the choice; junk falls back to the enrolled list.
    expect(studentScreenNames(Livewire::withQueryParams(['enrolment' => 'none'])->test(StudentIndex::class)))->toBe(['Voided Only', 'Never Enrolled'])
        ->and(studentScreenNames(Livewire::withQueryParams(['enrolment' => 'junk'])->test(StudentIndex::class)))->toBe(['Enrolled One']);
});

it('lists the students not enrolled in a year other than the current one, and the enrolled again once the choice is cleared (R1)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $next = inSchool($a, function () use ($s): AcademicYear {
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        app(EnrolStudent::class)->handle(Student::factory()->create(['first_name' => 'This', 'last_name' => 'Year', 'admission_no' => 'N-1']), $s['va'], CarbonImmutable::parse('2026-03-01'));
        app(EnrolStudent::class)->handle(Student::factory()->create(['first_name' => 'Next', 'last_name' => 'Year', 'admission_no' => 'N-2']), sectionIn($next, $s['six'], 'A'), CarbonImmutable::parse('2027-01-01'));

        return $next;
    });
    ActsInSchool::setupAdmin($a);

    $index = Livewire::withQueryParams(['year' => $next->id, 'enrolment' => 'none'])->test(StudentIndex::class)->assertSet('year', $next->id);
    expect(studentScreenNames($index))->toBe(['This Year']);

    // Cleared: that year's enrolled students, the year kept.
    $index->set('enrolment', '')->assertSet('year', $next->id);
    expect(studentScreenNames($index))->toBe(['Next Year']);

    // And the other way round, chosen after the year.
    $index->set('enrolment', 'none');
    expect(studentScreenNames($index))->toBe(['This Year']);
});

it('changes section from the screen as a dated placement', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    [$student, $enrolment, $unplaced] = inSchool($a, function () use ($s): array {
        $student = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji']);
        $enrolment = app(EnrolStudent::class)->handle($student, $s['va'], CarbonImmutable::parse('2026-03-01'));

        return [$student, $enrolment, Student::factory()->create(['first_name' => 'Not', 'last_name' => 'Placed'])];
    });
    $admin = ActsInSchool::setupAdmin($a);
    ActsInSchool::none();

    // The student page links to it for a manager, on the class tab.
    http()->actingAs($admin, 'web');
    http()->get("/s/{$a->slug}/students/{$student->id}?tab=office")->assertOk()->assertSee("/students/{$student->id}/change-section");
    http()->get("/s/{$a->slug}/students/{$student->id}/change-section")->assertOk()->assertSee('2026 · V · A');

    ActsInSchool::signedIn($a, $admin);
    $screen = Livewire::test(ChangeSectionScreen::class, ['student' => $student])
        // The date defaults to the school's today (was pinned to the day this test was written).
        ->assertSet('enrolmentId', $enrolment->id)->assertSet('changeOn', app(SchoolClock::class)->today()->toDateString());
    // Only the other sections of the student's own year and class are offered.
    $sections = $screen->viewData('sections');
    expect(is_array($sections) ? array_keys($sections) : [])->toBe([$s['vb']->id]);
    expect(fn () => $screen->set('enrolmentId', (string) Str::uuid7()))->toThrow(CannotUpdateLockedPropertyException::class);

    // Refusals show under their field and change nothing.
    $screen->set('section', $s['via']->id)->set('changeOn', '2026-11-20')->call('save')->assertHasErrors(['section']);
    $screen->set('section', $s['vb']->id)->set('changeOn', '2026-02-01')->call('save')->assertHasErrors(['changeOn']);
    $screen->set('changeOn', 'not a date')->call('save')->assertHasErrors(['changeOn']);
    $screen->set('section', '')->set('changeOn', '2026-11-20')->call('save')->assertHasErrors(['section']);
    expect(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->count())->toBe(1);

    $screen->set('section', $s['vb']->id)->set('changeOn', '2026-11-20')->call('save')
        ->assertRedirect(route('people.students.show', ['school' => $a, 'student' => $student, 'tab' => 'office']));

    $placements = EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get();
    expect($placements->map(fn (EnrolmentPlacement $p): array => [$p->section_id, $p->starts_on->toDateString(), $p->ends_on?->toDateString()])->all())
        ->toBe([[$s['va']->id, '2026-03-01', '2026-11-19'], [$s['vb']->id, '2026-11-20', null]])
        ->and(Enrolment::query()->findOrFail($enrolment->id)->class_id)->toBe($s['five']->id);

    // A student with no section to change: the page says so, and a save is refused under the section.
    Livewire::test(ChangeSectionScreen::class, ['student' => $unplaced])->assertOk()->assertSet('enrolmentId', '')
        ->assertSee(__('people.change_section.not_placed'))
        ->set('section', $s['vb']->id)->call('save')->assertHasErrors(['section']);

    // A facilitator reads the student but cannot change their section, nor see the link.
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    ActsInSchool::none();
    http()->actingAs($facilitator, 'web');
    http()->get("/s/{$a->slug}/students/{$student->id}?tab=office")->assertOk()->assertDontSee("/students/{$student->id}/change-section");
    http()->get("/s/{$a->slug}/students/{$student->id}/change-section")->assertForbidden();
});

it('lets only a school admin change a student\'s section in a closed year, at the Action and on the screen (O18)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    [$closedA, $closedB, $student, $enrolment, $current] = inSchool($a, function () use ($s): array {
        $year = AcademicYear::factory()->create(['name' => '2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
        $ca = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $s['five']->id, 'name' => 'A']);
        $cb = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $s['five']->id, 'name' => 'B']);
        // Still active in last year's section (not promoted), so the closed year's enrolment is the one to change.
        // Enrolled before the year closed: a closed year takes no enrolments (fix N2).
        $student = Student::factory()->create(['first_name' => 'Last', 'last_name' => 'Year']);
        $enrolment = app(EnrolStudent::class)->handle($student, $ca, CarbonImmutable::parse('2025-03-01'));
        $year->forceFill(['status' => AcademicYearStatus::Closed])->save();
        $now = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['va'], CarbonImmutable::parse('2026-03-01'));

        return [$ca, $cb, $student, $enrolment, $now];
    });
    $refusal = 'section_id|people.change_section.closed_year';
    $placements = fn (): int => EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->count();

    // Support manages students, but not a closed year's sections: refused at the Action, before anything else.
    ActsInSchool::asSupport($a);
    expect(refusedWith(fn () => app(ChangeSection::class)->handle($enrolment, $closedB, CarbonImmutable::parse('2025-06-01'))))->toBe($refusal)
        ->and($placements())->toBe(1)
        // Positive control: the same access changes a current year's section.
        ->and(refusedWith(fn () => app(ChangeSection::class)->handle($current, $s['vb'], CarbonImmutable::parse('2026-11-20'))))->toBeNull();

    // On the screen: no link from the student page, and the screen itself is refused.
    Livewire::test(StudentShow::class, ['student' => $student])->set('tab', 'office')->assertDontSee("/students/{$student->id}/change-section");
    Livewire::test(ChangeSectionScreen::class, ['student' => $student])->assertForbidden();

    // With no access bound at all (a job, the console), it stays as it is.
    app()->forgetInstance(AccessContext::class);
    expect(refusedWith(fn () => app(ChangeSection::class)->handle($enrolment, $closedB, CarbonImmutable::parse('2025-06-01'))))->toBe($refusal);
    ActsInSchool::none();

    // The school admin may, from the screen.
    ActsInSchool::signedIn($a, $admin);
    Livewire::test(StudentShow::class, ['student' => $student])->set('tab', 'office')->assertSee("/students/{$student->id}/change-section");
    $screen = Livewire::test(ChangeSectionScreen::class, ['student' => $student])->assertSet('enrolmentId', $enrolment->id);
    $sections = $screen->viewData('sections');
    expect(is_array($sections) ? array_keys($sections) : [])->toBe([$closedB->id]);
    $screen->set('section', $closedB->id)->set('changeOn', '2025-06-01')->call('save')
        ->assertRedirect(route('people.students.show', ['school' => $a, 'student' => $student, 'tab' => 'office']));
    ActsInSchool::none();

    $rows = inSchool($a, fn () => EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get());
    expect($rows->map(fn (EnrolmentPlacement $p): array => [$p->section_id, $p->starts_on->toDateString(), $p->ends_on?->toDateString()])->all())
        ->toBe([[$closedA->id, '2025-03-01', '2025-05-31'], [$closedB->id, '2025-06-01', null]]);
});

it('promotes a year from the screen with sections copied forward and repeaters excluded', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $names = ['Promoted Ana' => 'va', 'Promoted Bem' => 'vb', 'Repeats Year' => 'va', 'Top Class' => 'via'];
    [$next, $students] = inSchool($a, function () use ($s, $names): array {
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $students = [];
        foreach ($names as $name => $section) {
            [$first, $last] = explode(' ', $name);
            $students[$name] = Student::factory()->create(['first_name' => $first, 'last_name' => $last]);
            app(EnrolStudent::class)->handle($students[$name], $s[$section], CarbonImmutable::parse('2026-03-01'));
        }

        return [$next, $students];
    });
    $admin = ActsInSchool::setupAdmin($a);
    $before = studentScreenCounts($a);

    // 1. The years: this year to the next, joining on the next year's first day (today is not in it).
    $page = Livewire::test(PromoteScreen::class)
        ->assertSet('step', 0)->assertSet('fromYear', $s['year']->id)->assertSet('toYear', $next->id)->assertSet('joinOn', '2027-01-01');
    $page->set('joinOn', '2028-01-01')->call('next')->assertSet('step', 0)->assertHasErrors(['joinOn']);
    $page->set('joinOn', '2027-01-04')->call('next')->assertSet('step', 1)->assertHasNoErrors();

    // 2. Copy the sections forward.
    $page->call('copySections')->assertSee(trans_choice('people.promotion.copied', 3));
    $sixA = Section::query()->where('academic_year_id', $next->id)->where('class_id', $s['six']->id)->where('name', 'A')->firstOrFail();
    expect(Section::query()->where('academic_year_id', $next->id)->count())->toBe(3);
    $page->call('next')->assertSet('step', 2);

    // 3. The map: each section to the next class's section of the same name; the top class goes nowhere.
    expect($page->get('map'))->toBe([$s['va']->id => $sixA->id, $s['vb']->id => '', $s['via']->id => '']);
    $page->set("map.{$s['vb']->id}", $sixA->id)->call('next')->assertSet('step', 3)->assertHasNoErrors();

    // 4. The exceptions: those who would be promoted, to tick.
    $page->assertSee('Repeats Year')->assertDontSee('Top Class')
        ->set('except', [$students['Repeats Year']->id])->call('next')->assertSet('step', 4);

    // 5. Confirm with the count; the skipped are listed with the reason. Nothing is written until the run.
    $page->assertSee(trans_choice('people.promotion.confirm_count', 2))
        ->assertSee('Top Class')->assertSee(__(PromotionSkip::Unmapped->labelKey()));
    expect(Enrolment::query()->where('academic_year_id', $next->id)->count())->toBe(0);

    // 6. Run: the outcome stays on the page, with who was skipped and who was kept back.
    $page->call('save')->assertSet('step', 5)
        ->assertSee(trans_choice('people.promotion.done', 2))
        ->assertSee('Top Class')->assertSee(__(PromotionSkip::Unmapped->labelKey()))->assertSee('Repeats Year')
        ->assertHasNoErrors();

    foreach (['Promoted Ana', 'Promoted Bem'] as $name) {
        $enrolment = Enrolment::query()->where('student_id', $students[$name]->id)->where('academic_year_id', $next->id)->firstOrFail();
        expect($enrolment->class_id)->toBe($s['six']->id)->and($enrolment->joined_on->toDateString())->toBe('2027-01-04')
            ->and($enrolment->currentPlacement?->section_id)->toBe($sixA->id)
            ->and(Enrolment::query()->where('student_id', $students[$name]->id)->where('academic_year_id', $s['year']->id)->value('status'))->toBe(EnrolmentStatus::Completed);
    }
    foreach (['Repeats Year', 'Top Class'] as $name) {
        expect(Enrolment::query()->where('student_id', $students[$name]->id)->where('academic_year_id', $next->id)->exists())->toBeFalse()
            ->and(Enrolment::query()->where('student_id', $students[$name]->id)->where('academic_year_id', $s['year']->id)->value('status'))->toBe(EnrolmentStatus::Active);
    }
    expect(studentScreenCounts($a)['enrolments'])->toBe($before['enrolments'] + 2);

    // Only a promotion holder: the page, and each write of a page mounted by one.
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::none();
    http()->actingAs($principal, 'web');
    http()->get("/s/{$a->slug}/promotion")->assertForbidden();
    http()->actingAs($admin, 'web');
    http()->get("/s/{$a->slug}/promotion")->assertOk();
    foreach (['next', 'copySections', 'save'] as $method) {
        ActsInSchool::signedIn($a, $admin);
        $mounted = Livewire::test(PromoteScreen::class)->call('next');
        ActsInSchool::signedIn($a, $principal);
        $mounted->call($method)->assertForbidden();
    }
});

it('copies sections forward from the promotion page only into a later year that is not closed', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $closed = inSchool($a, fn (): AcademicYear => AcademicYear::factory()->closed()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']));
    ActsInSchool::setupAdmin($a);

    $page = Livewire::test(PromoteScreen::class)->set('toYear', $closed->id)->call('copySections');
    $page->assertHasErrors(['toYear']);
    expect(Section::query()->where('academic_year_id', $closed->id)->count())->toBe(0);
    $page->set('toYear', $s['year']->id)->call('next')->assertSet('step', 0)->assertHasErrors(['toYear']);

    // A school with no years yet still opens the page.
    [, $b] = twoSchools();
    ActsInSchool::setupAdmin($b);
    Livewire::test(PromoteScreen::class)->assertOk()->call('next')->assertHasErrors(['fromYear']);
});

it('sends a refused run back to the step that owns the field, having promoted no one', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    [$next, $target] = inSchool($a, function () use ($s): array {
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        app(EnrolStudent::class)->handle(Student::factory()->create(), $s['va'], CarbonImmutable::parse('2026-03-01'));

        return [$next, Section::factory()->create(['academic_year_id' => $next->id, 'class_id' => $s['six']->id, 'name' => 'A'])];
    });
    ActsInSchool::setupAdmin($a);

    $page = Livewire::test(PromoteScreen::class)->call('next')->call('next')->assertSet("map.{$s['va']->id}", $target->id)
        ->call('next')->call('next')->assertSet('step', 4)->assertSee(trans_choice('people.promotion.confirm_count', 1));
    // The target section is voided after the confirm: the run refuses it, on the map.
    app(VoidSection::class)->handle(Section::query()->findOrFail($target->id), 'made by mistake');
    $page->call('save')->assertSet('step', 2)->assertSee(__('people.promotion.section_void'));
    expect(Enrolment::query()->where('academic_year_id', $next->id)->count())->toBe(0);
});

it('suggests the map again after sections are copied on a second visit to the sections step', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $next = inSchool($a, fn (): AcademicYear => AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']));
    ActsInSchool::setupAdmin($a);

    // To the map before copying: nothing to map to.
    $page = Livewire::test(PromoteScreen::class)->call('next')->call('next')->assertSet('step', 2)
        ->assertSet("map.{$s['va']->id}", '');
    $page->call('back')->call('copySections')->call('next')->assertSet('step', 2);

    $sixA = Section::query()->where('academic_year_id', $next->id)->where('class_id', $s['six']->id)->where('name', 'A')->firstOrFail();
    $page->assertSet("map.{$s['va']->id}", $sixA->id);
});

it('saves the student\'s own tabs together and keeps every other tab\'s edits after a tab save (fix I1)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);
    $student = app(AdmitStudent::class)->handle(new Admission(
        student: ['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => 'A-101'],
        guardians: ['mother' => ['name' => 'Dechen', 'phone' => '17112233', 'email' => 'dechen@example.com']],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true, section: $s['va'], joinedOn: '2026-11-14',
    ));

    // The student tab and the address tab edited, saved from the address tab: both are kept.
    $form = Livewire::test(StudentEdit::class, ['student' => $student])
        ->set('details.firstName', 'Pema Choden')
        ->set('tab', 'address')->set('details.presentVillage', 'Changzamtog')
        ->call('save');
    $form->assertSet('tab', 'address');
    $form->assertHasNoErrors();
    $form->assertNoRedirect();
    expect(session('status'))->toBe(__('people.students.saved', ['name' => 'Pema Choden Dorji']))
        ->and($student->fresh()?->first_name)->toBe('Pema Choden')
        ->and($student->fresh()?->present_village)->toBe('Changzamtog');

    // A parents edit, not saved, survives a save of the office tab.
    $form->set('tab', 'parents')->set('guardians.mother.occupation', 'Nurse')
        ->set('tab', 'office')->set('details.officeRemarks', 'Transferred in')->call('save');
    $form->assertSet('guardians.mother.occupation', 'Nurse');
    $form->assertHasNoErrors();
    $form->assertNoRedirect();
    expect($student->fresh()?->office_remarks)->toBe('Transferred in')
        ->and(Guardian::query()->where('name', 'Dechen')->value('occupation'))->toBeNull();

    // Saved from its own tab, it is stored.
    $form->set('tab', 'parents')->call('save')->assertHasNoErrors();
    expect(Guardian::query()->where('name', 'Dechen')->value('occupation'))->toBe('Nurse');
});

it('refuses removing a parent on the edit form instead of saying it saved, and says a parent\'s changes reach all their children (fix I2)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    ActsInSchool::setupAdmin($a);
    $student = app(AdmitStudent::class)->handle(new Admission(
        student: ['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => 'A-101'],
        guardians: ['mother' => ['name' => 'Dechen', 'phone' => '17112233', 'email' => 'dechen@example.com'], 'father' => ['name' => 'Karma', 'phone' => '17445566', 'email' => 'karma@example.com']],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true, section: $s['va'], joinedOn: '2026-11-14',
    ));

    $form = Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'parents')
        ->assertSee(__('people.students.parents_shared_hint'));
    foreach (['name', 'cid', 'occupation', 'workAddress', 'phone', 'email'] as $field) {
        $form->set("guardians.mother.{$field}", '');
    }
    $form->set('guardians.father.occupation', 'Farmer')->call('save')->assertSet('tab', 'parents');
    expect(livewireErrors($form)->first('guardians.mother.name'))->toBe(__('people.students.parent_cannot_remove'))
        ->and(session('status'))->toBeNull()
        ->and(GuardianStudent::query()->where('student_id', $student->id)->where('role', 'mother')->exists())->toBeTrue()
        // Nothing of the tab is saved.
        ->and(Guardian::query()->where('name', 'Karma')->value('occupation'))->toBeNull();

    // The add form has nobody to share with yet: no hint.
    studentScreenWalk($s['va'], admissionNo: 'A-102')->call('back')->assertSet('step', 2)
        ->assertDontSee(__('people.students.parents_shared_hint'));
});

it('refuses to enrol into a closed year, for everyone, in the Action and the add form\'s dry run (fix N2)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $closed = inSchool($a, function () use ($s): Section {
        $year = AcademicYear::factory()->closed()->create(['name' => '2024', 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31']);

        return Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $s['five']->id, 'name' => 'A']);
    });
    // The school admin, who may change a closed year's sections (O18), may not enrol into one either.
    ActsInSchool::setupAdmin($a);
    $student = Student::factory()->create();

    expect(refusedWith(fn () => app(EnrolStudent::class)->handle($student, $closed, CarbonImmutable::parse('2024-06-01'))))->toBe('section_id|people.enrolment.year_closed');

    $admission = new Admission(
        student: ['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => 'A-301'],
        emergencyContacts: [['name' => 'Ugyen', 'phone' => '77112200']],
        enrolment: true, section: $closed, joinedOn: '2024-06-01',
    );
    expect(refusedWith(fn () => app(AdmitStudent::class)->check($admission)))->toBe('enrolment.section_id|people.enrolment.year_closed')
        ->and(refusedWith(fn () => app(AdmitStudent::class)->handle($admission)))->toBe('enrolment.section_id|people.enrolment.year_closed')
        ->and(Enrolment::query()->count())->toBe(0);
});

it('shows a promotion run that met a racing enrolment as a refusal on the confirm step, having promoted no one (fix N3)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    [$next, $target, $student] = inSchool($a, function () use ($s): array {
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $student = Student::factory()->create();
        app(EnrolStudent::class)->handle($student, $s['va'], CarbonImmutable::parse('2026-03-01'));

        return [$next, Section::factory()->create(['academic_year_id' => $next->id, 'class_id' => $s['six']->id, 'name' => 'A']), $student];
    });
    ActsInSchool::setupAdmin($a);

    $page = Livewire::test(PromoteScreen::class)->call('next')->call('next')->call('next')->call('next')
        ->assertSet('step', 4)->assertSee(trans_choice('people.promotion.confirm_count', 1));
    raceEnrolmentInto($target, $student);

    $page->call('save')->assertSet('step', 4)->assertSee(__('people.promotion.changed_meanwhile'));
    expect(Enrolment::query()->where('academic_year_id', $next->id)->count())->toBe(0)
        ->and(Enrolment::query()->where('student_id', $student->id)->sole()->status)->toBe(EnrolmentStatus::Active);
});

it('finds a student by their full name, in either order, on the list (fix N4)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    inSchool($a, function () use ($s): void {
        foreach ([['Pema', 'Dorji', 'P-1'], ['Pema', 'Wangmo', 'P-2'], ['Karma', 'Dorji', 'P-3']] as [$first, $last, $no]) {
            app(EnrolStudent::class)->handle(Student::factory()->create(['first_name' => $first, 'last_name' => $last, 'admission_no' => $no]), $s['va'], CarbonImmutable::parse('2026-03-01'));
        }
    });
    ActsInSchool::setupAdmin($a);

    $index = Livewire::test(StudentIndex::class);
    foreach (['Pema Dorji' => ['Pema Dorji'], ' dorji   PEMA ' => ['Pema Dorji'], 'pema' => ['Pema Dorji', 'Pema Wangmo'], 'Pema P-2' => ['Pema Wangmo'], 'Pema Tenzin' => []] as $term => $names) {
        $index->set('search', $term);
        expect(studentScreenNames($index))->toBe($names);
    }
});

it('keeps back only students who are still candidates after the map changes (fix N7)', function (): void {
    [$a] = twoSchools();
    $s = studentScreenSetup($a);
    $kept = inSchool($a, function () use ($s): Student {
        AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $kept = Student::factory()->create(['first_name' => 'Ticked', 'last_name' => 'Once']);
        app(EnrolStudent::class)->handle($kept, $s['va'], CarbonImmutable::parse('2026-03-01'));
        app(EnrolStudent::class)->handle(Student::factory()->create(['first_name' => 'Other', 'last_name' => 'Pupil']), $s['vb'], CarbonImmutable::parse('2026-03-01'));

        return $kept;
    });
    ActsInSchool::setupAdmin($a);

    $page = Livewire::test(PromoteScreen::class)->call('next')->call('copySections')->call('next')->assertSet('step', 2);
    $sixA = Section::query()->where('class_id', $s['six']->id)->where('name', 'A')->where('academic_year_id', '!=', $s['year']->id)->firstOrFail();
    $page->set("map.{$s['vb']->id}", $sixA->id)->call('next')->assertSet('step', 3)->set('except', [$kept->id]);

    // Back to the map: V-A now goes nowhere, so its student is no longer a candidate, nor kept back.
    $page->call('back')->set("map.{$s['va']->id}", '')->call('next')->assertSet('step', 3)->assertSet('except', []);
    $page->call('next')->assertSet('step', 4);
    $preview = $page->viewData('preview');
    expect(is_array($preview) ? $preview['kept'] : null)->toBe([]);
});

/**
 * Task 22: in $school, signed in as a school admin, Pema and her brother Tashi share their father Karma (primary for
 * both); Pema's mother is Dechen.
 *
 * @return array{pema: Student, tashi: Student, karma: Guardian, dechen: Guardian}
 */
function parentsTabSetup(School $school): array
{
    ActsInSchool::setupAdmin($school);
    $pema = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji']);
    $tashi = Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Dorji']);
    $karma = app(SaveGuardian::class)->handle(['name' => 'Karma', 'phone' => '17112233', 'email' => 'karma@example.com']);
    $dechen = app(SaveGuardian::class)->handle(['name' => 'Dechen', 'phone' => '17445566', 'email' => 'dechen@example.com']);
    app(LinkGuardian::class)->handle($karma, $pema, true, GuardianRole::Father);
    app(LinkGuardian::class)->handle($dechen, $pema, false, GuardianRole::Mother);
    app(LinkGuardian::class)->handle($karma, $tashi, true, GuardianRole::Father);

    return ['pema' => $pema, 'tashi' => $tashi, 'karma' => $karma, 'dechen' => $dechen];
}

it('removes a parent from the Parents tab with a reason, warning on the last and on the primary', function (): void {
    [$a] = twoSchools();
    ['pema' => $pema, 'tashi' => $tashi, 'karma' => $karma, 'dechen' => $dechen] = parentsTabSetup($a);

    $form = Livewire::test(StudentEdit::class, ['student' => $pema])->set('tab', 'parents')
        ->assertSee(__('people.students.remove_parent'));

    // Karma: primary, and the father of Tashi too, who keeps him.
    $form->call('askRemove', 'father')
        ->assertSee(__('people.students.remove_confirm', ['name' => 'Karma', 'student' => 'Pema Dorji']))
        ->assertSee(__('people.students.remove_others', ['names' => 'Tashi Dorji']))
        ->assertSee(__('people.students.remove_primary'))
        ->assertDontSee(__('people.students.remove_last'));
    $form->set('reason', '  ')->call('removeParent');
    expect(livewireErrors($form)->first('reason'))->toBe(__('people.guardian.end_reason_required'))
        ->and(GuardianStudent::query()->current()->where('student_id', $pema->id)->count())->toBe(2);
    $form->set('reason', 'Lives with his new family')->call('removeParent');
    $form->assertHasNoErrors();
    $form->assertSet('asking', '');
    $form->assertSet('guardians.father.name', '');
    $form->assertSet('guardians.mother.name', 'Dechen');
    expect(session('status'))->toBe(__('people.students.removed', ['name' => 'Karma', 'student' => 'Pema Dorji']))
        ->and($pema->guardians()->pluck('guardians.id')->all())->toBe([$dechen->id])
        ->and($tashi->guardians()->pluck('guardians.id')->all())->toBe([$karma->id])
        ->and(Guardian::query()->findOrFail($karma->id)->name)->toBe('Karma');

    // Dechen: the last parent, with no other child here; no primary to warn about.
    $form->call('askRemove', 'mother')
        ->assertSee(__('people.students.remove_last'))
        ->assertDontSee(__('people.students.remove_primary'))
        ->assertDontSee(__('people.students.remove_others', ['names' => 'Tashi Dorji']));
    $form->set('reason', 'Entered by mistake')->call('removeParent')->assertHasNoErrors();
    expect($pema->guardians()->count())->toBe(0);

    // A slot with no parent offers nothing to remove; a confirm sent without the dialog does nothing.
    $form->call('askRemove', 'guardian')->assertSet('asking', '');
    $form->call('removeParent')->assertHasNoErrors();

    // A blanked slot is still refused, never taken as a removal.
    $student = parentsTabSetup($a)['tashi'];
    $blank = Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'parents');
    foreach (['name', 'phone', 'email'] as $field) {
        $blank->set("guardians.father.{$field}", '');
    }
    $blank->call('save');
    expect(livewireErrors($blank)->first('guardians.father.name'))->toBe(__('people.students.parent_cannot_remove'));
});

it('replaces a parent as a different person without changing the shared guardian', function (): void {
    [$a] = twoSchools();
    ['pema' => $pema, 'tashi' => $tashi, 'karma' => $karma] = parentsTabSetup($a);

    // Typing a new person over the Father slot asks before anything is saved.
    $form = Livewire::test(StudentEdit::class, ['student' => $pema])->set('tab', 'parents')
        ->set('guardians.father.name', 'Sonam')->set('guardians.father.phone', '17998877')->set('guardians.father.email', 'sonam@example.com')->call('save');
    $form->assertSee(__('people.students.change_confirm', ['name' => 'Karma']))->assertSee(__('people.students.change_hint', ['name' => 'Karma']));
    expect(session('status'))->toBeNull()
        ->and(Guardian::query()->findOrFail($karma->id)->name)->toBe('Karma');

    // A different person needs a reason.
    $form->set('reason', '')->call('confirmDifferent');
    expect(livewireErrors($form)->first('reason'))->toBe(__('people.guardian.end_reason_required'));
    $form->set('reason', 'Karma is not the father')->call('confirmDifferent');
    $form->assertHasNoErrors();
    $form->assertSet('guardians.father.name', 'Sonam');
    $form->assertSet('changeQuestion', null);

    $sonam = Guardian::query()->where('name', 'Sonam')->sole();
    $ended = GuardianStudent::query()->ended()->where('student_id', $pema->id)->sole();
    expect(Guardian::query()->findOrFail($karma->id)->only(['name', 'phone']))->toBe(['name' => 'Karma', 'phone' => '+97517112233'])
        ->and($ended->guardian_id)->toBe($karma->id)
        ->and($ended->end_reason)->toBe('Karma is not the father')
        ->and(GuardianStudent::query()->current()->where('student_id', $pema->id)->where('role', 'father')->sole()->guardian_id)->toBe($sonam->id)
        ->and($tashi->guardians()->pluck('guardians.id')->all())->toBe([$karma->id]);

    // The new person's contacts belong to a guardian the school has: the O8 question follows, and a no keeps
    // everything as it was (the unlink and the link are one transaction).
    app(SaveGuardian::class)->handle(['name' => 'Yangchen', 'phone' => '17334455', 'email' => 'yangchen@example.com']);
    $form->set('guardians.father.name', 'Yangchen')->set('guardians.father.phone', '17334455')->set('guardians.father.email', 'yangchen@example.com')->call('save');
    $form->set('reason', 'Wrong person again')->call('confirmDifferent');
    $form->assertSee(__('people.students.reuse_confirm', ['name' => 'Yangchen']));
    $form->call('cancelReuse');
    expect(GuardianStudent::query()->current()->where('student_id', $pema->id)->where('role', 'father')->sole()->guardian_id)->toBe($sonam->id);
});

it('saves a correction to the same person on the shared guardian and says so', function (): void {
    [$a] = twoSchools();
    ['pema' => $pema, 'tashi' => $tashi, 'karma' => $karma] = parentsTabSetup($a);

    $form = Livewire::test(StudentEdit::class, ['student' => $pema])->set('tab', 'parents')
        ->set('guardians.father.name', 'Karma Tenzin')->set('guardians.father.phone', '17998877')->call('save')
        ->assertSee(__('people.students.change_confirm', ['name' => 'Karma']));
    $form->call('confirmCorrection');
    $form->assertHasNoErrors();
    $form->assertSet('changeQuestion', null);

    expect(session('status'))->toBe(__('people.students.saved_correction', ['name' => 'Pema Dorji']))
        ->and(Guardian::query()->findOrFail($karma->id)->only(['name', 'phone']))->toBe(['name' => 'Karma Tenzin', 'phone' => '+97517998877'])
        ->and(GuardianStudent::query()->ended()->count())->toBe(0)
        ->and($tashi->guardians()->sole()->name)->toBe('Karma Tenzin');

    // A change to anything but the name and contacts is no question.
    $form->set('guardians.father.occupation', 'Farmer')->call('save');
    $form->assertHasNoErrors();
    $form->assertSet('changeQuestion', null);
    expect(Guardian::query()->findOrFail($karma->id)->occupation)->toBe('Farmer');
});

it('shows past parents with the day and the reason to those who may manage students only', function (): void {
    [$a] = twoSchools();
    ['pema' => $pema] = parentsTabSetup($a);
    http()->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00', 'Asia/Thimphu'));
    $link = GuardianStudent::query()->current()->where('student_id', $pema->id)->where('role', 'father')->sole();
    app(UnlinkGuardian::class)->handle($link, 'Lives with his new family');

    Livewire::test(StudentShow::class, ['student' => $pema])->set('tab', 'parents')
        ->assertSee(__('people.students.past_parents'))
        ->assertSee('Karma')->assertSee('2026-11-20')->assertSee('Lives with his new family');

    // Other tabs do not list them.
    Livewire::test(StudentShow::class, ['student' => $pema])->set('tab', 'student')->assertDontSee(__('people.students.past_parents'));

    // A facilitator reads the record, not the past parents.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Facilitator));
    Livewire::test(StudentShow::class, ['student' => $pema])->set('tab', 'parents')
        ->assertDontSee(__('people.students.past_parents'))->assertDontSee('Lives with his new family')->assertSee('Dechen');
});

it('asks again about a slot typed over after its answer, and refuses a new person who keeps the old one\'s email', function (): void {
    [$a] = twoSchools();
    ['pema' => $pema, 'karma' => $karma] = parentsTabSetup($a);
    app(SaveGuardian::class)->handle(['name' => 'Karma', 'phone' => '17112233', 'email' => 'karma@example.com'], $karma);

    // A correction answered, then the save refused elsewhere (the mother's email), then another person typed in:
    // the old answer does not carry over to what was typed after it.
    $form = Livewire::test(StudentEdit::class, ['student' => $pema])->set('tab', 'parents')
        ->set('guardians.father.name', 'Karma Tenzin')->set('guardians.mother.email', 'not-an-email')->call('save');
    $form->call('confirmCorrection');
    expect(livewireErrors($form)->has('guardians.mother.email'))->toBeTrue();
    $form->set('guardians.mother.email', 'dechen@example.com')->set('guardians.father.name', 'Sonam')->set('guardians.father.phone', '17998877')->call('save');
    $form->assertSet('changeQuestion.name', 'Karma');
    expect(Guardian::query()->findOrFail($karma->id)->name)->toBe('Karma');

    // A different person, but the old father's email is still in the slot: refused on the email, nothing kept.
    $form->set('reason', 'Not the father')->call('confirmDifferent');
    expect(livewireErrors($form)->first('guardians.father.email'))->toBe(__('people.guardian.slot_kept_old_contact', ['name' => 'Karma']))
        ->and(GuardianStudent::query()->ended()->count())->toBe(0)
        ->and(Guardian::query()->findOrFail($karma->id)->only(['name', 'email']))->toBe(['name' => 'Karma', 'email' => 'karma@example.com']);

    // With his own email typed in, the new person replaces him.
    $form->set('guardians.father.email', 'sonam@example.com')->call('save');
    $form->set('reason', 'Not the father')->call('confirmDifferent');
    $form->assertHasNoErrors();
    expect(GuardianStudent::query()->current()->where('student_id', $pema->id)->where('role', 'father')->sole()->guardian?->name)->toBe('Sonam');
});

// Review M1, M2: filling in a contact the parent had none of is a correction; another CID is asked about.
it('asks about another CID on a filled slot, but not about a first phone or email', function (): void {
    [$a] = twoSchools();
    ['pema' => $pema, 'dechen' => $dechen] = parentsTabSetup($a);
    app(SaveGuardian::class)->handle(['name' => 'Dechen', 'cid' => '11111111111'], $dechen);
    // Stored before every parent had an email (A4): the first email typed in is a correction, not another person.
    $dechen->refresh()->forceFill(['email' => null])->save();

    $form = Livewire::test(StudentEdit::class, ['student' => $pema])->set('tab', 'parents')
        ->set('guardians.mother.email', 'dechen@example.com')->call('save');
    $form->assertHasNoErrors();
    $form->assertSet('changeQuestion', null);
    expect(Guardian::query()->findOrFail($dechen->id)->email)->toBe('dechen@example.com');

    $form->set('guardians.mother.cid', '22222222222')->call('save');
    $form->assertSet('changeQuestion.name', 'Dechen');
    expect(Guardian::query()->findOrFail($dechen->id)->cid)->toBe('11111111111');
});

// Review M3: a removal keeps what is typed in the other slots; only the removed slot is cleared.
it('keeps unsaved typing on the Parents tab when a parent is removed', function (): void {
    [$a] = twoSchools();
    ['pema' => $pema] = parentsTabSetup($a);

    $form = Livewire::test(StudentEdit::class, ['student' => $pema])->set('tab', 'parents')
        ->set('guardians.mother.occupation', 'Nurse')
        ->call('askRemove', 'father')->set('reason', 'Moved')->call('removeParent');
    $form->assertHasNoErrors();
    $form->assertSet('guardians.mother.occupation', 'Nurse');
    $form->assertSet('guardians.father.name', '');
    $form->assertSet('primaryGuardian', '');
});

// Review M6: a link made before the slots existed is listed on the Parents tab and can be removed too.
it('removes a parent linked before the slots existed', function (): void {
    [$a] = twoSchools();
    ['pema' => $pema] = parentsTabSetup($a);
    $old = GuardianStudent::factory()->create(['student_id' => $pema->id, 'guardian_id' => Guardian::factory()->create(['name' => 'Ap Old'])->id]);

    $form = Livewire::test(StudentEdit::class, ['student' => $pema])->set('tab', 'parents')
        ->assertSee(__('people.students.unslotted_parents'))->assertSee('Ap Old');
    $form->call('askRemoveUnslotted', $old->id)->assertSee(__('people.students.remove_confirm', ['name' => 'Ap Old', 'student' => 'Pema Dorji']));
    $form->set('reason', 'Not a parent')->call('removeParent');
    $form->assertHasNoErrors();
    // The list is gone with its only parent (the flash still names him).
    $form->assertDontSee(__('people.students.unslotted_parents'));
    expect(GuardianStudent::query()->findOrFail($old->id)->end_reason)->toBe('Not a parent');

    // A slotted link or another student's link is not offered this way.
    $form->call('askRemoveUnslotted', GuardianStudent::query()->current()->where('student_id', $pema->id)->where('role', 'father')->sole()->id)->assertSet('asking', '');
    // Text that is not an id does nothing (it never reaches the uuid column).
    $form->call('askRemoveUnslotted', 'not an id')->assertOk()->assertSet('asking', '');
});
