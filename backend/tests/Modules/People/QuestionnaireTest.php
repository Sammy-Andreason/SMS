<?php

declare(strict_types=1);

use App\Modules\People\Actions\SaveQuestionnaire;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Dzongkhag;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\Nps2027;
use App\Modules\People\Questionnaires\Sensitivity;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<mixed>  $answers
 * @param  array<string, mixed>  $details
 */
function saveAnswers(School $school, Student $student, array $answers, array $details = [], string $definition = Nps2027::KEY): StudentQuestionnaire
{
    return inSchool($school, fn (): StudentQuestionnaire => app(SaveQuestionnaire::class)->handle($student, $definition, $answers, $details));
}

/**
 * @param  array<mixed>  $answers
 */
function answersRefusal(School $school, Student $student, array $answers, string $definition = Nps2027::KEY): ?FieldError
{
    try {
        saveAnswers($school, $student, $answers, [], $definition);
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

function questionnaireOf(School $school, Student $student): ?StudentQuestionnaire
{
    return inSchool($school, fn (): ?StudentQuestionnaire => StudentQuestionnaire::query()->where('student_id', $student->id)->first());
}

it('defines the pilot questionnaire with every label translated, and the three sensitivities', function (): void {
    $definition = Definition::current();
    $lang = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
    $lang = is_array($lang) ? $lang : [];

    expect($definition->key())->toBe(Nps2027::KEY)
        ->and(Definition::find(Nps2027::KEY)?->key())->toBe(Nps2027::KEY)
        ->and(Definition::find('nope'))->toBeNull()
        ->and($definition->allergyQuestion())->toBe(['allergies', 'details'])
        ->and($definition->section('allergies')?->sensitivity)->toBe(Sensitivity::Health);

    $sensitivities = [];
    foreach ($definition->sections() as $section) {
        $sensitivities[$section->key] = $section->sensitivity;
    }
    expect(array_keys(array_filter($sensitivities, fn (Sensitivity $s): bool => $s === Sensitivity::Health)))->toBe(['allergies', 'learning_support', 'health', 'well_being'])
        ->and(array_keys(array_filter($sensitivities, fn (Sensitivity $s): bool => $s === Sensitivity::Partnership)))->toBe(['communication', 'expectations', 'feedback', 'contributions'])
        ->and(array_keys(array_filter($sensitivities, fn (Sensitivity $s): bool => $s === Sensitivity::Profile)))->toBe(['learning_goals', 'comfort', 'favourites', 'food', 'eccd', 'anything_else']);

    $missing = [];
    foreach ([...$definition->labelKeys(), ...array_map(fn (Dzongkhag $d): string => $d->labelKey(), Dzongkhag::cases())] as $key) {
        if (! is_string($lang[$key] ?? null) || $lang[$key] === '') {
            $missing[] = $key;
        }
    }
    expect($missing)->toBe([]);
});

it('saves answers validated against the definition and refuses unknown questions', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn (): Student => Student::factory()->create());

    $saved = saveAnswers($a, $student, [
        'communication' => ['update_frequency' => 'monthly', 'methods' => ['email', 'facilitator_meetings', 'email'], 'same_day_concerns' => '  Any injury. '],
        'eccd' => ['rest_preference' => 'quiet_rest'],
    ], ['completed_on' => '2026-11-10', 'acknowledged_by' => 'Sonam Tobgay', 'acknowledged_on' => '2026-11-10']);

    expect($saved->definition)->toBe(Nps2027::KEY)
        ->and($saved->answers)->toBe([
            // Multi-choice kept once each, in the definition's order; text trimmed.
            'communication' => ['update_frequency' => 'monthly', 'methods' => ['facilitator_meetings', 'email'], 'same_day_concerns' => 'Any injury.'],
            'eccd' => ['rest_preference' => 'quiet_rest'],
        ])
        ->and($saved->health_answers)->toBeNull()
        ->and($saved->completed_on?->toDateString())->toBe('2026-11-10')
        ->and($saved->acknowledged_by)->toBe('Sonam Tobgay');

    // A merge: an answer not given keeps its value, a blank one is removed, and the response is the same row.
    $again = saveAnswers($a, $student, ['communication' => ['update_frequency' => null, 'methods' => []], 'food' => ['water_reminders' => 'yes']]);
    expect($again->id)->toBe($saved->id)
        // Read back from jsonb, which keeps its own key order.
        ->and(questionnaireOf($a, $student)?->answers)->toEqual([
            'communication' => ['same_day_concerns' => 'Any injury.'],
            'eccd' => ['rest_preference' => 'quiet_rest'],
            'food' => ['water_reminders' => 'yes'],
        ])
        ->and(questionnaireOf($a, $student)?->acknowledged_by)->toBe('Sonam Tobgay');

    // Refusals name the field and write nothing.
    expect(answersRefusal($a, $student, ['communication' => ['favourite_colour' => 'blue']])?->messageKey)->toBe('people.questionnaire.question_unknown')
        ->and(answersRefusal($a, $student, ['hobbies' => ['x' => 'y']])?->field)->toBe('answers')
        ->and(answersRefusal($a, $student, ['communication' => 'monthly'])?->field)->toBe('answers')
        ->and(answersRefusal($a, $student, [0 => ['x' => 'y']])?->field)->toBe('answers')
        ->and(answersRefusal($a, $student, ['communication' => ['update_frequency' => 'hourly']])?->field)->toBe('communication.update_frequency')
        ->and(answersRefusal($a, $student, ['communication' => ['methods' => ['email', 'pigeon']]])?->field)->toBe('communication.methods')
        ->and(answersRefusal($a, $student, ['communication' => ['methods' => 'email']])?->messageKey)->toBe('people.questionnaire.answer_invalid')
        ->and(answersRefusal($a, $student, ['learning_goals' => ['goals' => str_repeat('a', 2001)]])?->field)->toBe('learning_goals.goals')
        ->and(answersRefusal($a, $student, ['learning_goals' => ['goals' => 'x']], 'some-other-form')?->messageKey)->toBe('people.questionnaire.definition_unknown')
        ->and(questionnaireOf($a, $student)?->answers)->toHaveKeys(['communication', 'food'])
        ->and(questionnaireOf($a, $student)?->answers)->not->toHaveKey('learning_goals');

    $detail = null;
    try {
        saveAnswers($a, $student, [], ['signed_by' => 'x']);
    } catch (FieldError $e) {
        $detail = $e;
    }
    expect($detail?->field)->toBe('details');

    // One response per student and definition, at the database.
    inSchool($a, fn () => expectViolation(fn () => StudentQuestionnaire::factory()->create(['student_id' => $student->id]), 'student_questionnaires_school_id_student_id_definition_unique'));
});

it('stores health answers encrypted, apart from the other answers, and redacts them in the audit log', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn (): Student => Student::factory()->create());

    // A blank allergy note for a student without one starts no questionnaire response.
    inSchool($a, fn (): Student => app(SaveStudent::class)->handle(['allergies' => '  '], $student));
    expect(questionnaireOf($a, $student))->toBeNull();

    // The badge follows the stored row even when the caller's instance is stale.
    $stale = inSchool($a, fn (): ?Student => Student::query()->find($student->id));

    $saved = saveAnswers($a, $student, [
        'health' => ['medication' => 'yes', 'medication_details' => 'Inhaler before games'],
        'learning_support' => ['need' => 'discuss'],
        'favourites' => ['favourites' => 'Dinosaur books'],
    ]);

    expect($saved->answers)->toBe(['favourites' => ['favourites' => 'Dinosaur books']])
        ->and($saved->health_answers)->toBe([
            'learning_support' => ['need' => 'discuss'],
            'health' => ['medication' => 'yes', 'medication_details' => 'Inhaler before games'],
        ])
        ->and(array_keys($saved->toArray()))->not->toContain('health_answers');

    $raw = inSchool($a, fn (): array => dbRow('select answers::text as answers, health_answers from student_questionnaires where id = ?', [$saved->id]));
    expect($raw['answers'])->not->toContain('Inhaler')
        ->and($raw['health_answers'])->toBeString()
        ->and($raw['health_answers'])->not->toContain('Inhaler')
        ->and($raw['health_answers'])->not->toContain('medication');

    // The admission form's allergy note lands in the health answers through SaveStudent, and sets the badge.
    inSchool($a, fn (): Student => app(SaveStudent::class)->handle(['allergies' => 'Peanuts: EpiPen in the office'], $student));
    $stored = questionnaireOf($a, $student);
    expect($stored?->health_answers['allergies'] ?? null)->toBe(['details' => 'Peanuts: EpiPen in the office'])
        ->and($stored?->health_answers['health']['medication'] ?? null)->toBe('yes')
        ->and(inSchool($a, fn (): ?bool => Student::query()->find($student->id)?->hasAllergyNote()))->toBeTrue();

    // An unchanged save writes no audit row; clearing the allergy clears the badge.
    $before = count(inSchool($a, fn (): array => dbStrings('select id from audit_events where subject_id = ?', [$saved->id])));
    saveAnswers($a, $student, ['health' => ['medication' => 'yes']]);
    expect(inSchool($a, fn (): array => dbStrings('select id from audit_events where subject_id = ?', [$saved->id])))->toHaveCount($before);

    expect($stale?->has_allergy_note)->toBeFalse();
    saveAnswers($a, $stale ?? $student, ['allergies' => ['details' => '']]);
    expect(inSchool($a, fn (): ?bool => Student::query()->find($student->id)?->hasAllergyNote()))->toBeFalse()
        ->and(studentAllergyRefusal($a, $student))->toBe('people.student.allergies_invalid');

    $audit = inSchool($a, fn (): array => dbStrings("select coalesce(\"before\"::text, '') || coalesce(\"after\"::text, '') from audit_events where subject_id = ?", [$saved->id]));
    expect($audit)->not->toBeEmpty();
    foreach ($audit as $json) {
        expect($json)->not->toContain('Inhaler')
            ->and($json)->not->toContain('Peanuts')
            ->and($json)->not->toContain('discuss')
            ->and($json)->toContain('"health_answers": "[redacted]"');
    }
});

function studentAllergyRefusal(School $school, Student $student): ?string
{
    try {
        inSchool($school, fn (): Student => app(SaveStudent::class)->handle(['allergies' => str_repeat('a', 2001)], $student));
    } catch (FieldError $e) {
        return $e->messageKey;
    }

    return null;
}

it('clears a stored allergy note through SaveStudent even when the caller\'s student is stale', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn (): Student => Student::factory()->create());
    $stale = inSchool($a, fn (): ?Student => Student::query()->find($student->id)) ?? $student;

    inSchool($a, fn (): Student => app(SaveStudent::class)->handle(['allergies' => 'Peanuts'], $student));
    expect($stale->has_allergy_note)->toBeFalse();

    inSchool($a, fn (): Student => app(SaveStudent::class)->handle(['allergies' => ''], $stale));

    expect(inSchool($a, fn (): ?bool => Student::query()->find($student->id)?->hasAllergyNote()))->toBeFalse()
        ->and(questionnaireOf($a, $student)?->health_answers)->toBeNull();
});

/**
 * The SQL of every row-locking select $callback runs, in order.
 *
 * @return list<string>
 */
function lockingSelects(Closure $callback): array
{
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });

    $callback();

    return $locks;
}

it('stores an empty set of plain answers as a JSON object', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn (): Student => Student::factory()->create());

    $saved = saveAnswers($a, $student, ['health' => ['medication' => 'no']]);

    expect(inSchool($a, fn (): array => dbRow('select answers::text as answers from student_questionnaires where id = ?', [$saved->id]))['answers'])->toBe('{}');
});

it('locks the student before the response when the allergy is saved, and leaves the student alone otherwise', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn (): Student => Student::factory()->create());
    saveAnswers($a, $student, ['learning_goals' => ['goals' => 'Reading']]);

    $locks = lockingSelects(fn () => saveAnswers($a, $student, ['allergies' => ['details' => 'Dust']]));
    expect($locks)->toHaveCount(2)
        ->and($locks[0])->toContain('from "students"')
        ->and($locks[1])->toContain('from "student_questionnaires"');

    // No allergy among the answers: the student is neither locked nor written.
    $before = inSchool($a, fn (): int => count(dbStrings('select id from audit_events where subject_id = ?', [$student->id])));
    $locks = lockingSelects(fn () => saveAnswers($a, $student, ['learning_goals' => ['goals' => 'Writing']]));
    expect($locks)->toHaveCount(1)
        ->and($locks[0])->toContain('from "student_questionnaires"')
        ->and(inSchool($a, fn (): int => count(dbStrings('select id from audit_events where subject_id = ?', [$student->id]))))->toBe($before);

    // The allergy given again unchanged: the student is locked but not written.
    saveAnswers($a, $student, ['allergies' => ['details' => 'Dust']]);
    expect(inSchool($a, fn (): int => count(dbStrings('select id from audit_events where subject_id = ?', [$student->id]))))->toBe($before);
});
