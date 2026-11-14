<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\Question;
use App\Modules\People\Questionnaires\QuestionKind;
use App\Modules\People\Questionnaires\Sensitivity;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Saves a student's answers to one questionnaire definition (ARCHITECTURE 3.15), creating the student's response
 * to it on the first save, in one transaction.
 *
 * $answers is nested section key => question key => answer, validated against the definition before anything is
 * written: an unknown section or question is refused (FieldError on answers), and so is an answer that is not a
 * choice of its question, or text longer than FieldInput::MAX_LONG_TEXT (FieldError on "section.question"). A text answer
 * is trimmed; a multi-choice answer is a list of its choices (kept once each, in the definition's order).
 *
 * Saving is a merge, as SaveStudent's absent keys are: a question not given keeps its answer, and a blank answer
 * (null, '' or an empty list) removes it. So the admission form's allergy note (SaveStudent) and the questionnaire
 * can be saved apart. Answers land by their section's sensitivity: health sections in the encrypted
 * health_answers, the others in answers. An unchanged part is not written again (no audit row, no re-encryption).
 * The student's has_allergy_note follows the definition's allergy answer.
 *
 * $details (optional) holds the response's own fields: completed_on and acknowledged_on (Y-m-d, blank for none)
 * and acknowledged_by (who signed the privacy acknowledgement). An absent key keeps the value; an unknown key is
 * refused (FieldError on details).
 */
final readonly class SaveQuestionnaire
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * Typed loosely on purpose: the answers come from a screen, and each is checked against the definition.
     *
     * @param  array<mixed>  $answers
     * @param  array<string, mixed>  $details
     */
    public function handle(Student $student, string $definition, array $answers, array $details = []): StudentQuestionnaire
    {
        $this->current->require();

        $found = Definition::find($definition) ?? throw new FieldError('definition', 'people.questionnaire.definition_unknown');
        $given = self::parse($found, $answers);
        $fields = self::details($details);

        try {
            return DB::transaction(fn (): StudentQuestionnaire => $this->save($student, $found, $given, $fields));
        } catch (UniqueConstraintViolationException) {
            // The student's first response was created at the same moment by another save; it exists now.
            return DB::transaction(fn (): StudentQuestionnaire => $this->save($student, $found, $given, $fields));
        }
    }

    /**
     * @param  array<string, array<string, string|list<string>|null>>  $given
     * @param  array<string, string|null>  $fields
     */
    private function save(Student $student, Definition $definition, array $given, array $fields): StudentQuestionnaire
    {
        // The student first, then the response: SaveStudent's order, so the two paths cannot deadlock; locked as every
        // related write locks it (Student::lockForRelatedWrite), then read for its badge. Only when the allergy is
        // among the answers, as only then can its badge change.
        $allergy = $definition === Definition::current() ? $definition->allergyQuestion() : null;
        $stored = null;
        if ($allergy !== null && array_key_exists($allergy[1], $given[$allergy[0]] ?? [])) {
            Student::lockForRelatedWrite($student->id);
            $stored = Student::query()->findOrFail($student->id);
        }

        $response = StudentQuestionnaire::query()
            ->where('student_id', $student->id)
            ->where('definition', $definition->key())
            ->lockForUpdate()
            ->first();

        if ($response === null && self::allBlank($given) && array_filter($fields, fn (?string $value): bool => $value !== null) === []) {
            // Nothing to keep for a student with no response yet (a blank allergy note, a blank form): none is started.
            return new StudentQuestionnaire(['student_id' => $student->id, 'definition' => $definition->key()]);
        }

        $response ??= new StudentQuestionnaire(['student_id' => $student->id, 'definition' => $definition->key()]);

        // Read once each: health_answers decrypts on every read.
        $storedAnswers = self::ordered($definition, $response->exists ? $response->answers : []);
        $storedHealth = self::ordered($definition, $response->health_answers ?? []);
        $answers = $storedAnswers;
        $health = $storedHealth;

        foreach ($given as $sectionKey => $questions) {
            $isHealth = $definition->sections()[$sectionKey]->sensitivity === Sensitivity::Health;

            foreach ($questions as $questionKey => $value) {
                if ($isHealth) {
                    $health = self::put($health, $sectionKey, $questionKey, $value);
                } else {
                    $answers = self::put($answers, $sectionKey, $questionKey, $value);
                }
            }
        }

        $answers = self::ordered($definition, $answers);
        $health = self::ordered($definition, $health);

        // jsonb keeps its own key order, so Eloquent would see a reordered but equal set as changed: compared here.
        if (! $response->exists || $answers !== $storedAnswers) {
            $response->answers = $answers;
        }

        // Stored as encrypted text, in this order: Eloquent finds an unchanged set clean by itself.
        $response->health_answers = $health === [] ? null : $health;

        $response->fill($fields)->save();

        if ($stored !== null) {
            $hasNote = isset($health[$allergy[0]][$allergy[1]]);

            if ($stored->has_allergy_note !== $hasNote) {
                $stored->has_allergy_note = $hasNote;
                $stored->save();
            }

            $student->has_allergy_note = $hasNote;
            $student->syncOriginalAttribute('has_allergy_note');
        }

        return $response;
    }

    /**
     * @param  array<string, array<string, string|list<string>|null>>  $given
     */
    private static function allBlank(array $given): bool
    {
        foreach ($given as $questions) {
            foreach ($questions as $value) {
                if ($value !== null) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, array<string, string|list<string>>>  $answers
     * @param  string|list<string>|null  $value
     * @return array<string, array<string, string|list<string>>>
     */
    private static function put(array $answers, string $section, string $question, string|array|null $value): array
    {
        if ($value === null) {
            unset($answers[$section][$question]);

            if (($answers[$section] ?? null) === []) {
                unset($answers[$section]);
            }
        } else {
            $answers[$section][$question] = $value;
        }

        return $answers;
    }

    /**
     * The answers in the definition's order of sections and questions, so an unchanged set compares equal.
     *
     * @param  array<string, array<string, string|list<string>>>  $answers
     * @return array<string, array<string, string|list<string>>>
     */
    private static function ordered(Definition $definition, array $answers): array
    {
        $ordered = [];
        foreach ($definition->sections() as $sectionKey => $section) {
            foreach (array_keys($section->questions) as $questionKey) {
                if (isset($answers[$sectionKey][$questionKey])) {
                    $ordered[$sectionKey][$questionKey] = $answers[$sectionKey][$questionKey];
                }
            }
        }

        return $ordered;
    }

    /**
     * The given answers, each parsed to its stored form (null to remove it).
     *
     * @param  array<mixed>  $answers
     * @return array<string, array<string, string|list<string>|null>>
     */
    private static function parse(Definition $definition, array $answers): array
    {
        $unknown = new FieldError('answers', 'people.questionnaire.question_unknown');
        $parsed = [];

        foreach ($answers as $sectionKey => $questions) {
            $section = is_string($sectionKey) ? $definition->section($sectionKey) : null;

            if ($section === null || ! is_array($questions)) {
                throw $unknown;
            }

            foreach ($questions as $questionKey => $value) {
                $question = is_string($questionKey) ? $section->question($questionKey) : null;

                if ($question === null) {
                    throw $unknown;
                }

                $parsed[$section->key][$question->key] = self::value($question, $value, new FieldError("{$section->key}.{$question->key}", 'people.questionnaire.answer_invalid'));
            }
        }

        return $parsed;
    }

    /**
     * @return string|list<string>|null
     */
    private static function value(Question $question, mixed $value, FieldError $invalid): string|array|null
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        return match ($question->kind) {
            QuestionKind::Text => FieldInput::text($value, $invalid, FieldInput::MAX_LONG_TEXT),
            QuestionKind::Choice => is_string($value) && in_array($value, $question->choices, true) ? $value : throw $invalid,
            QuestionKind::MultiChoice => self::choices($question, $value, $invalid),
        };
    }

    /**
     * @return list<string>
     */
    private static function choices(Question $question, mixed $value, FieldError $invalid): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw $invalid;
        }

        foreach ($value as $choice) {
            if (! is_string($choice) || ! in_array($choice, $question->choices, true)) {
                throw $invalid;
            }
        }

        return array_values(array_intersect($question->choices, $value));
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, string|null>
     */
    private static function details(array $details): array
    {
        $fields = [];

        foreach ($details as $key => $value) {
            $fields[$key] = match ($key) {
                'completed_on' => FieldInput::date($value, new FieldError('completed_on', 'people.questionnaire.completed_on_invalid')),
                'acknowledged_on' => FieldInput::date($value, new FieldError('acknowledged_on', 'people.questionnaire.acknowledged_on_invalid')),
                'acknowledged_by' => FieldInput::text($value, new FieldError('acknowledged_by', 'people.questionnaire.acknowledged_by_invalid')),
                default => throw new FieldError('details', 'people.questionnaire.detail_unknown'),
            };
        }

        return $fields;
    }
}
