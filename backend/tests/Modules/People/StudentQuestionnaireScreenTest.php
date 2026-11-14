<?php

declare(strict_types=1);

use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveQuestionnaire;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\Livewire\Students\Create as StudentCreate;
use App\Modules\People\Livewire\Students\Edit as StudentEdit;
use App\Modules\People\Livewire\Students\Show as StudentShow;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\People\Questionnaires\Nps2027;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

afterEach(function (): void {
    ActsInSchool::none();
});

/** Distinctive answers, one per part, so a page or a snapshot that carries one is caught. */
const QUESTIONNAIRE_HEALTH_MARK = 'Asthma-HQ7';
const QUESTIONNAIRE_ALLERGY_MARK = 'Peanuts-HQ7';
const QUESTIONNAIRE_PARTNER_MARK = 'Partner-PQ7';
const QUESTIONNAIRE_PROFILE_MARK = 'Profile-CQ7';

/**
 * A school with a current year and class V in sections A and B, each with its own class facilitator, and a student
 * placed in V-A who has answers in all three parts.
 *
 * @return array{school: School, student: Student, va: Section, vb: Section, classFacilitator: User, otherFacilitator: User}
 */
function questionnaireScreenSetup(): array
{
    $school = School::factory()->create();
    $classFacilitator = ActsInSchool::userWithRole($school, Role::Facilitator, 'cf-va@example.com');
    $otherFacilitator = ActsInSchool::userWithRole($school, Role::Facilitator, 'cf-vb@example.com');
    $staffA = ActsInSchool::staffOf($school, 'cf-va@example.com');
    $staffB = ActsInSchool::staffOf($school, 'cf-vb@example.com');

    return inSchool($school, function () use ($school, $staffA, $staffB, $classFacilitator, $otherFacilitator): array {
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $va = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A', 'class_facilitator_staff_id' => $staffA->id]);
        $vb = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'B', 'class_facilitator_staff_id' => $staffB->id]);
        $student = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji']);
        app(EnrolStudent::class)->handle($student, $va, CarbonImmutable::parse('2026-03-01'));
        app(SaveQuestionnaire::class)->handle($student, Nps2027::KEY, [
            'allergies' => ['details' => QUESTIONNAIRE_ALLERGY_MARK],
            'health' => ['condition' => 'yes', 'condition_details' => QUESTIONNAIRE_HEALTH_MARK],
            'communication' => ['same_day_concerns' => QUESTIONNAIRE_PARTNER_MARK],
            'learning_goals' => ['goals' => QUESTIONNAIRE_PROFILE_MARK],
        ]);

        return ['school' => $school, 'student' => $student->refresh(), 'va' => $va, 'vb' => $vb, 'classFacilitator' => $classFacilitator, 'otherFacilitator' => $otherFacilitator];
    });
}

/** Asserts $content (a page, or a component's HTML with its state) carries none of $needles. */
function questionnaireLacks(string $content, string ...$needles): void
{
    foreach ($needles as $needle) {
        expect(str_contains($content, $needle))->toBeFalse("Found [{$needle}].");
    }
}

/**
 * The component's state as the browser receives it (the snapshot of its last request), as JSON.
 *
 * @param  Testable<covariant Component>  $component
 */
function questionnaireState(Testable $component): string
{
    // Testable exposes the snapshot only through its magic getter.
    return (string) json_encode($component->__get('snapshot'));
}

/** The student page's Questionnaire tab, over HTTP as $user: the whole response, the Livewire snapshot included. */
function questionnaireTabPage(School $school, User $user, Student $student): string
{
    return (string) http()->actingAs($user, 'web')->get("/s/{$school->slug}/students/{$student->id}?tab=questionnaire")->assertOk()->getContent();
}

it('hides health and support from a librarian and from another section\'s facilitator', function (): void {
    $s = questionnaireScreenSetup();
    $librarian = ActsInSchool::userWithRole($s['school'], Role::Librarian);

    // A librarian does not view students at all: neither the page nor the component.
    http()->actingAs($librarian, 'web')->get("/s/{$s['school']->slug}/students/{$s['student']->id}?tab=questionnaire")->assertForbidden();
    ActsInSchool::signedIn($s['school'], $librarian);
    Livewire::test(StudentShow::class, ['student' => $s['student']])->assertForbidden();
    ActsInSchool::none();

    // Another section's facilitator reads the child profile, and nothing of health: no part, no button, no answer
    // in the page or the state it carries; opening it is refused and reads nothing.
    $page = questionnaireTabPage($s['school'], $s['otherFacilitator'], $s['student']);
    expect($page)->toContain(QUESTIONNAIRE_PROFILE_MARK);
    questionnaireLacks($page, QUESTIONNAIRE_HEALTH_MARK, QUESTIONNAIRE_ALLERGY_MARK, e(__('people.questionnaire.part.health')), e(__('people.questionnaire.show_health')));

    ActsInSchool::signedIn($s['school'], $s['otherFacilitator']);
    $show = Livewire::test(StudentShow::class, ['student' => $s['student']])->set('tab', 'questionnaire');
    $show->call('openHealth')->assertForbidden();
    ActsInSchool::none();
    expect(healthViews($s['school'], $s['student']))->toBe(0);

    // Positive control: the student's own class facilitator is offered the part, still closed (nothing read yet),
    // and opening it shows the answers, read once.
    $page = questionnaireTabPage($s['school'], $s['classFacilitator'], $s['student']);
    expect($page)->toContain(e(__('people.questionnaire.show_health')))
        ->and(healthViews($s['school'], $s['student']))->toBe(0);
    questionnaireLacks($page, QUESTIONNAIRE_HEALTH_MARK);
    ActsInSchool::signedIn($s['school'], $s['classFacilitator']);
    Livewire::test(StudentShow::class, ['student' => $s['student']])->set('tab', 'questionnaire')
        ->call('openHealth')->assertSee(QUESTIONNAIRE_HEALTH_MARK)->assertSee(QUESTIONNAIRE_ALLERGY_MARK);
    ActsInSchool::none();
    expect(healthViews($s['school'], $s['student']))->toBe(1);
});

it('audits each open of health and support once, and not on every update', function (): void {
    $s = questionnaireScreenSetup();
    $principal = ActsInSchool::userWithRole($s['school'], Role::Principal);
    $views = fn (): int => healthViews($s['school'], $s['student']);

    // The page alone reads nothing.
    questionnaireTabPage($s['school'], $principal, $s['student']);
    expect($views())->toBe(0);

    // The student page (read only): open shows the answers, once audited; they are never in the component state.
    ActsInSchool::signedIn($s['school'], $principal);
    $show = Livewire::test(StudentShow::class, ['student' => $s['student']])->set('tab', 'questionnaire');
    expect($views())->toBe(0);
    $show->call('openHealth')->assertSee(QUESTIONNAIRE_HEALTH_MARK)->assertSee(QUESTIONNAIRE_ALLERGY_MARK);
    expect($views())->toBe(1);
    questionnaireLacks(questionnaireState($show), QUESTIONNAIRE_HEALTH_MARK, QUESTIONNAIRE_ALLERGY_MARK);

    // Another update reads nothing again (the part is closed again; it is not re-read to be shown).
    $show->call('$refresh')->assertDontSee(QUESTIONNAIRE_HEALTH_MARK);
    $show->set('tab', 'student')->set('tab', 'questionnaire');
    expect($views())->toBe(1);

    // Each open is one more read.
    $show->call('openHealth');
    expect($views())->toBe(2);
    ActsInSchool::none();

    // The edit tab (an editor who may see health): open once, then type and re-render as often as needed.
    ActsInSchool::setupAdmin($s['school']);
    $form = Livewire::test(StudentEdit::class, ['student' => $s['student']])->set('tab', 'questionnaire');
    expect($views())->toBe(2);
    $form->assertSet('health', []);
    questionnaireLacks(questionnaireState($form).$form->html(), QUESTIONNAIRE_HEALTH_MARK);
    $form->call('openHealth')->assertSet('health.health.condition_details', QUESTIONNAIRE_HEALTH_MARK);
    expect($views())->toBe(3);
    $form->set('health.health.medication', 'no')->set('questionnaire.learning_goals.goals', 'Writing')->call('$refresh');
    expect($views())->toBe(3);

    // Closing, or leaving the tab, drops the answers from the state.
    $form->call('closeHealth')->assertSet('health', []);
    questionnaireLacks(questionnaireState($form).$form->html(), QUESTIONNAIRE_HEALTH_MARK);
    $form->call('openHealth')->set('tab', 'parents')->assertSet('health', []);
    expect($views())->toBe(4);
});

it('shows the partnership part only to the school admin and the principal, not to a facilitator', function (): void {
    $s = questionnaireScreenSetup();
    $admin = ActsInSchool::userWithRole($s['school'], Role::SchoolAdmin);
    $principal = ActsInSchool::userWithRole($s['school'], Role::Principal);

    foreach ([$admin, $principal] as $user) {
        expect(questionnaireTabPage($s['school'], $user, $s['student']))
            ->toContain(QUESTIONNAIRE_PARTNER_MARK)->toContain(e(__('people.questionnaire.part.partnership')));
    }

    // Not even the student's own class facilitator, who may see health: not in the page, nor in its state.
    foreach ([$s['classFacilitator'], $s['otherFacilitator']] as $facilitator) {
        $page = questionnaireTabPage($s['school'], $facilitator, $s['student']);
        expect($page)->toContain(QUESTIONNAIRE_PROFILE_MARK);
        questionnaireLacks($page, QUESTIONNAIRE_PARTNER_MARK, e(__('people.questionnaire.part.partnership')));
    }
});

it('edits the questionnaire on its tab, health only once opened, and says saved only when something was (M3)', function (): void {
    $s = questionnaireScreenSetup();
    ActsInSchool::setupAdmin($s['school']);
    $stored = fn (): StudentQuestionnaire => StudentQuestionnaire::query()->where('student_id', $s['student']->id)->firstOrFail();

    // A profile and a partnership answer, health left closed: the stored health answers and the badge stay.
    $form = Livewire::test(StudentEdit::class, ['student' => $s['student']])->set('tab', 'questionnaire')
        ->assertSet('questionnaire.learning_goals.goals', QUESTIONNAIRE_PROFILE_MARK)
        ->set('questionnaire.learning_goals.goals', 'Writing')->set('questionnaire.communication.methods', ['email', 'phone_calls'])
        ->set('questionnaireDetails.completedOn', '2026-11-10')
        ->call('save');
    $form->assertHasNoErrors();
    $form->assertRedirect(route('people.students.edit', ['school' => $s['school'], 'student' => $s['student'], 'tab' => 'questionnaire']));
    expect(session('status'))->toBe(__('people.students.saved', ['name' => 'Pema Dorji']))
        ->and($stored()->answers['learning_goals']['goals'])->toBe('Writing')
        ->and($stored()->answers['communication']['methods'])->toBe(['email', 'phone_calls'])
        ->and($stored()->completed_on?->toDateString())->toBe('2026-11-10')
        ->and($stored()->health_answers['allergies']['details'] ?? null)->toBe(QUESTIONNAIRE_ALLERGY_MARK)
        ->and($s['student']->fresh()?->hasAllergyNote())->toBeTrue();

    // M3: a save that changes nothing does not say it saved.
    session()->forget('status');
    $audit = count(auditTextIn($s['school'], $stored()->id));
    Livewire::test(StudentEdit::class, ['student' => $s['student']])->set('tab', 'questionnaire')->call('save')->assertHasNoErrors();
    expect(session('status'))->toBe(__('people.students.questionnaire_unchanged'))
        ->and(count(auditTextIn($s['school'], $stored()->id)))->toBe($audit);

    // A refused answer shows under its question, and saves nothing.
    $refused = Livewire::test(StudentEdit::class, ['student' => $s['student']])->set('tab', 'questionnaire')
        ->set('questionnaire.learning_goals.goals', str_repeat('x', 2001))->call('save');
    $refused->assertNoRedirect();
    $refused->assertHasErrors(['questionnaire.learning_goals.goals']);

    // Health opened: the allergy note cleared there takes the badge away.
    Livewire::test(StudentEdit::class, ['student' => $s['student']])->set('tab', 'questionnaire')
        ->call('openHealth')->set('health.allergies.details', '')->call('save')->assertHasNoErrors();
    expect($s['student']->fresh()?->hasAllergyNote())->toBeFalse()
        ->and($stored()->health_answers['health']['condition_details'] ?? null)->toBe(QUESTIONNAIRE_HEALTH_MARK);
    ActsInSchool::none();
});

it('lets support edit the child profile only, whatever the browser sends', function (): void {
    $s = questionnaireScreenSetup();
    $admin = ActsInSchool::userWithRole($s['school'], Role::SchoolAdmin);
    $stored = fn (): StudentQuestionnaire => StudentQuestionnaire::query()->where('student_id', $s['student']->id)->firstOrFail();

    // Support acts for the school admin but holds neither the health nor the partnership grant. Its access comes
    // from a support grant (Task 15), so it is bound here as the tenant middleware would bind it.
    ActsInSchool::asSupport($s['school'], $admin);
    expect(AccessContext::current()?->can('people.student.manage'))->toBeTrue()
        ->and(AccessContext::current()?->can(HealthAccess::PERMISSION))->toBeFalse();

    $form = Livewire::test(StudentEdit::class, ['student' => $s['student']])->set('tab', 'questionnaire');
    questionnaireLacks($form->html().questionnaireState($form), e(__('people.questionnaire.part.health')), e(__('people.questionnaire.part.partnership')), QUESTIONNAIRE_PARTNER_MARK, QUESTIONNAIRE_ALLERGY_MARK);
    expect($form->get('questionnaire'))->not->toHaveKey('communication');
    expect($form->get('health'))->toBe([]);
    $form->call('openHealth')->assertForbidden();

    Livewire::test(StudentEdit::class, ['student' => $s['student']])->set('tab', 'questionnaire')
        ->set('questionnaire.learning_goals.goals', 'Counting')
        ->set('questionnaire.communication.same_day_concerns', 'forged')
        ->set('health.allergies.details', 'forged')
        ->call('save')->assertHasNoErrors();

    expect($stored()->answers['learning_goals']['goals'])->toBe('Counting')
        ->and($stored()->answers['communication']['same_day_concerns'])->toBe(QUESTIONNAIRE_PARTNER_MARK)
        ->and($stored()->health_answers['allergies']['details'] ?? null)->toBe(QUESTIONNAIRE_ALLERGY_MARK);
});

/**
 * The add form walked to the questionnaire step (index 6) for a student "Tashi Dema", $admissionNo, in $section.
 *
 * @return Testable<StudentCreate>
 */
function questionnaireAddFormAtStep7(Section $section, string $admissionNo = 'Q-101'): Testable
{
    return Livewire::test(StudentCreate::class)
        ->set('details.firstName', 'Tashi')->set('details.lastName', 'Dema')->set('details.admissionNo', $admissionNo)
        ->call('next')->call('next')->call('next')->call('next')
        ->set('emergencyContacts.0.name', 'Ugyen')->set('emergencyContacts.0.phone', '77112200')->call('next')
        ->set('section', $section->id)->set('joinedOn', '2026-11-14')->call('next')
        ->assertSet('step', 6);
}

/** @return array{students: int, questionnaires: int, audit: int} */
function questionnaireAddCounts(School $school): array
{
    return inSchool($school, fn (): array => [
        'students' => Student::query()->count(),
        'questionnaires' => StudentQuestionnaire::query()->count(),
        'audit' => count(dbRows('select id from audit_events')),
    ]);
}

it('saves the add form\'s questionnaire answers in the same transaction, and a refusal there rolls back everything', function (): void {
    $s = questionnaireScreenSetup();
    ActsInSchool::setupAdmin($s['school']);
    $before = questionnaireAddCounts($s['school']);

    // Step 7 shows all three parts to the school admin, health open at once (nothing stored is read).
    $form = questionnaireAddFormAtStep7($s['va'])
        ->assertSee(__('people.questionnaire.part.health'))->assertSee(__('people.questionnaire.part.partnership'))->assertSee(__('people.questionnaire.part.profile'));

    // Next checks the answers by SaveQuestionnaire's own rules, and keeps nothing.
    $form->set('questionnaire.learning_goals.goals', str_repeat('x', 2001))->call('next')
        ->assertSet('step', 6)->assertHasErrors(['questionnaire.learning_goals.goals']);
    $form->set('questionnaire.learning_goals.goals', 'Reading')->set('health.allergies.details', 'Bee stings')
        ->set('questionnaire.feedback.methods', ['email'])->set('health.learning_support.need', 'discuss')
        ->call('next')->assertSet('step', 7)->assertSee('Bee stings')->assertHasNoErrors();
    expect(questionnaireAddCounts($s['school']))->toBe($before);

    // Refused at Review and save (an answer changed since the check): back to the questionnaire, nothing kept.
    $form->set('health.learning_support.need', 'perhaps')->call('save')->assertSet('step', 6);
    $form->assertNoRedirect();
    $form->assertHasErrors(['health.learning_support.need']);
    expect(questionnaireAddCounts($s['school']))->toBe($before);

    // Fixed: the student and the answers are saved together, the allergy badge with them.
    $form->set('health.learning_support.need', 'yes')->call('next')->call('save')->assertHasNoErrors();
    $student = Student::query()->where('admission_no', 'Q-101')->firstOrFail();
    $response = StudentQuestionnaire::query()->where('student_id', $student->id)->firstOrFail();
    expect($response->definition)->toBe(Nps2027::KEY)
        ->and($response->answers)->toEqual(['feedback' => ['methods' => ['email']], 'learning_goals' => ['goals' => 'Reading']])
        ->and($response->health_answers)->toEqual(['allergies' => ['details' => 'Bee stings'], 'learning_support' => ['need' => 'yes']])
        ->and($student->hasAllergyNote())->toBeTrue();
});

it('saves no questionnaire when step 7 is skipped', function (): void {
    $s = questionnaireScreenSetup();
    ActsInSchool::setupAdmin($s['school']);
    $before = questionnaireAddCounts($s['school']);

    questionnaireAddFormAtStep7($s['va'], 'Q-102')->call('next')->assertSet('step', 7)->call('save')->assertHasNoErrors();

    $student = Student::query()->where('admission_no', 'Q-102')->firstOrFail();
    expect(StudentQuestionnaire::query()->where('student_id', $student->id)->exists())->toBeFalse()
        ->and($student->hasAllergyNote())->toBeFalse()
        ->and(questionnaireAddCounts($s['school'])['questionnaires'])->toBe($before['questionnaires'])
        ->and(array_filter(auditTextIn($s['school'], $student->id), fn (string $row): bool => str_contains($row, 'questionnaire')))->toBe([]);
});

it('drops the health and partnership answers from the edit form\'s state once access to them is lost (fix I1)', function (): void {
    $s = questionnaireScreenSetup();
    $admin = ActsInSchool::setupAdmin($s['school']);

    // Open health on the edit tab: both the health and the partnership answers are in the state.
    $form = Livewire::test(StudentEdit::class, ['student' => $s['student']])->set('tab', 'questionnaire')->call('openHealth');
    expect(questionnaireState($form))->toContain(QUESTIONNAIRE_HEALTH_MARK)->toContain(QUESTIONNAIRE_PARTNER_MARK);

    // The user keeps the right to edit the student but loses health and partnership (bound as support would be).
    ActsInSchool::asSupport($s['school'], $admin);
    $form->call('$refresh')->assertSet('healthOpen', false);
    questionnaireLacks(questionnaireState($form).$form->html(), QUESTIONNAIRE_HEALTH_MARK, QUESTIONNAIRE_ALLERGY_MARK, QUESTIONNAIRE_PARTNER_MARK);

    // A save then writes the profile only; the stored health and partnership answers stay.
    $form->set('questionnaire.learning_goals.goals', 'After revoke')->call('save')->assertHasNoErrors();
    $stored = StudentQuestionnaire::query()->where('student_id', $s['student']->id)->firstOrFail();
    expect($stored->answers['learning_goals']['goals'])->toBe('After revoke')
        ->and($stored->answers['communication']['same_day_concerns'])->toBe(QUESTIONNAIRE_PARTNER_MARK)
        ->and($stored->health_answers['allergies']['details'] ?? null)->toBe(QUESTIONNAIRE_ALLERGY_MARK);
});

it('reads the stored answers into the edit form when it opens on the questionnaire tab', function (): void {
    $s = questionnaireScreenSetup();
    ActsInSchool::setupAdmin($s['school']);

    $form = Livewire::withQueryParams(['tab' => 'questionnaire'])->test(StudentEdit::class, ['student' => $s['student']])
        ->assertSet('tab', 'questionnaire')->assertSet('questionnaireLoaded', true);
    expect($form->get('questionnaire.learning_goals.goals'))->toBe(QUESTIONNAIRE_PROFILE_MARK);

    // A save straight away changes nothing.
    $form->call('save')->assertHasNoErrors();
    expect(StudentQuestionnaire::query()->where('student_id', $s['student']->id)->firstOrFail()->answers['learning_goals']['goals'])->toBe(QUESTIONNAIRE_PROFILE_MARK);
});
