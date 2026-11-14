<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\QuestionKind;
use App\Modules\People\Questionnaires\Sensitivity;
use DateTimeInterface;
use Illuminate\Support\Str;

/**
 * The student's questionnaire (ARCHITECTURE 3.15, owner decision O21) in its three parts, for the add form's step,
 * the edit form's tab and the student page's tab, so all three show the same questions by the same rules. The
 * questions come from the current definition, never from the screen's state.
 *
 * Who sees which part:
 *  - Health and support: HealthAccess (school admin, principal, the student's class facilitator; for a student
 *    not saved yet, those who see every student's). Its stored answers are read only through HealthAccess::read,
 *    which audits, and only when the viewer opens the part.
 *  - Partnership: holders of PARTNERSHIP (school admin and principal).
 *  - Child profile: anyone who may view the student.
 *
 * What is saved is built from the definition and the parts the viewer may see, so a value the browser sets for a
 * part it was not shown is never sent to SaveQuestionnaire (which would otherwise save it, or, being blank, remove
 * a stored answer).
 */
trait QuestionnaireParts
{
    /** The partnership part's permission (school admin and principal). */
    public const string PARTNERSHIP = 'people.student.partnership.view';

    /** Each part's heading. */
    private const array PART_LABELS = [
        'health' => 'people.questionnaire.part.health',
        'partnership' => 'people.questionnaire.part.partnership',
        'profile' => 'people.questionnaire.part.profile',
    ];

    /** The response's own fields (SaveQuestionnaire's $details), each with its label. */
    private const array DETAIL_FIELDS = [
        'completed_on' => 'people.questionnaire.field.completed_on',
        'acknowledged_by' => 'people.questionnaire.field.acknowledged_by',
        'acknowledged_on' => 'people.questionnaire.field.acknowledged_on',
    ];

    /**
     * The parts other than health that the signed-in user may see (Child profile always: they view the student).
     *
     * @return list<Sensitivity>
     */
    protected function answerParts(): array
    {
        return $this->may(self::PARTNERSHIP) ? [Sensitivity::Partnership, Sensitivity::Profile] : [Sensitivity::Profile];
    }

    /** Whether the signed-in user may see the health part: of $student, or of a student being added (null). */
    protected static function mayHealth(?Student $student): bool
    {
        $access = app(HealthAccess::class);

        return $student === null ? $access->seesEveryStudent() : $access->canView($student);
    }

    /**
     * The answers of $parts' sections as form state: every question, its stored answer or blank ('' or []).
     *
     * @param  list<Sensitivity>  $parts
     * @param  array<array-key, mixed>  $stored  section => question => answer
     * @return array<string, array<string, string|list<string>>>
     */
    protected static function answerState(array $parts, array $stored = []): array
    {
        $state = [];
        foreach (Definition::current()->sections() as $sectionKey => $section) {
            if (! in_array($section->sensitivity, $parts, true)) {
                continue;
            }

            foreach ($section->questions as $questionKey => $question) {
                $value = is_array($stored[$sectionKey] ?? null) ? ($stored[$sectionKey][$questionKey] ?? null) : null;
                $state[$sectionKey][$questionKey] = $question->kind === QuestionKind::MultiChoice
                    ? (is_array($value) ? array_values(array_filter($value, is_string(...))) : [])
                    : (is_string($value) ? $value : '');
            }
        }

        return $state;
    }

    /**
     * $state without the sections of parts not in $parts (and without any key the definition does not have).
     *
     * @template TSection
     *
     * @param  array<string, TSection>  $state
     * @param  list<Sensitivity>  $parts
     * @return array<string, TSection>
     */
    protected static function onlyParts(array $state, array $parts): array
    {
        $kept = [];
        foreach (Definition::current()->sections() as $sectionKey => $section) {
            if (array_key_exists($sectionKey, $state) && in_array($section->sensitivity, $parts, true)) {
                $kept[$sectionKey] = $state[$sectionKey];
            }
        }

        return $kept;
    }

    /**
     * The student's response to the current definition, without its health answers (those only via HealthAccess).
     */
    protected static function storedResponse(string $studentId): ?StudentQuestionnaire
    {
        return StudentQuestionnaire::query()->where('student_id', $studentId)->where('definition', Definition::current()->key())
            ->first(['id', 'school_id', 'student_id', 'definition', 'answers', 'completed_on', 'acknowledged_by', 'acknowledged_on']);
    }

    /**
     * The response's own fields as form state (camelCase keys).
     *
     * @return array<string, string>
     */
    protected static function detailState(?StudentQuestionnaire $response): array
    {
        $state = [];
        foreach (array_keys(self::DETAIL_FIELDS) as $field) {
            $value = $response?->getAttribute($field);
            $state[Str::camel($field)] = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : (is_string($value) ? $value : '');
        }

        return $state;
    }

    /**
     * SaveQuestionnaire's answers from the form state, for $parts only: each health section's from $health, every
     * other from $answers. With $blanks, a blank answer is sent (to remove a stored one); without, left out.
     *
     * @param  array<array-key, mixed>  $answers
     * @param  array<array-key, mixed>  $health
     * @param  list<Sensitivity>  $parts
     * @return array<string, array<string, mixed>>
     */
    protected static function answersPayload(array $answers, array $health, array $parts, bool $blanks): array
    {
        $payload = [];
        foreach (Definition::current()->sections() as $sectionKey => $section) {
            if (! in_array($section->sensitivity, $parts, true)) {
                continue;
            }

            // A section the state does not hold (a part granted after the form was opened) is not sent: left
            // out, its stored answers stay; sent blank, they would be removed.
            $state = $section->sensitivity === Sensitivity::Health ? $health : $answers;
            if (! is_array($state[$sectionKey] ?? null)) {
                continue;
            }
            $given = $state[$sectionKey];

            foreach (array_keys($section->questions) as $questionKey) {
                $value = $given[$questionKey] ?? null;
                if ($blanks || ! self::isBlank($value)) {
                    $payload[$sectionKey][$questionKey] = $value;
                }
            }
        }

        return $payload;
    }

    /**
     * SaveQuestionnaire's $details from the form state; with $blanks a blank field is sent, without it left out.
     *
     * @param  array<array-key, mixed>  $details
     * @return array<string, mixed>
     */
    protected static function detailsPayload(array $details, bool $blanks): array
    {
        $payload = [];
        foreach (array_keys(self::DETAIL_FIELDS) as $field) {
            $value = $details[Str::camel($field)] ?? null;
            if ($blanks || ! self::isBlank($value)) {
                $payload[$field] = $value;
            }
        }

        return $payload;
    }

    /**
     * Where the form shows each questionnaire field SaveQuestionnaire may refuse, under both its own name
     * (`learning_goals.goals`, the edit tab) and AdmitStudent's (`questionnaire.learning_goals.goals`).
     *
     * @return array<string, string>
     */
    protected static function questionnaireFieldNames(): array
    {
        $names = ['answers' => 'formError', 'definition' => 'formError', 'details' => 'formError'];
        foreach (Definition::current()->sections() as $sectionKey => $section) {
            $state = $section->sensitivity === Sensitivity::Health ? 'health' : 'questionnaire';
            foreach (array_keys($section->questions) as $questionKey) {
                $names["{$sectionKey}.{$questionKey}"] = "{$state}.{$sectionKey}.{$questionKey}";
            }
        }
        foreach (array_keys(self::DETAIL_FIELDS) as $field) {
            $names[$field] = 'questionnaireDetails.'.Str::camel($field);
        }

        $prefixed = [];
        foreach ($names as $field => $name) {
            $prefixed['questionnaire.'.$field] = $name;
        }

        return [...$names, ...$prefixed];
    }

    /**
     * The questionnaire to show, by part, in the definition's order. $health is how the health part shows: null
     * (not shown at all), 'closed' (offered, with its open button) or 'open'.
     *
     * Editable: every question as a field (`questionnaire.{section}.{question}`, health's under `health.`). Read
     * only: the answered questions as label and answer, sections and parts with none left out.
     *
     * @param  list<Sensitivity>  $parts  the parts besides health
     * @param  array<array-key, mixed>  $answers
     * @param  array<array-key, mixed>  $healthAnswers
     * @return list<array{key: string, label: string, state: string, sections: list<array{label: string, questions: list<array{name: string, label: string, kind: string, options: array<string, string>, shown: string}>}>}>
     */
    protected static function questionnaireView(array $parts, array $answers, ?string $health, array $healthAnswers, bool $editable): array
    {
        $definition = Definition::current();
        $view = [];

        foreach ([Sensitivity::Health, Sensitivity::Partnership, Sensitivity::Profile] as $part) {
            $isHealth = $part === Sensitivity::Health;
            if ($isHealth ? $health === null : ! in_array($part, $parts, true)) {
                continue;
            }

            $state = $isHealth ? (string) $health : 'open';
            $sections = [];

            foreach ($state === 'open' ? $definition->sections() : [] as $sectionKey => $section) {
                if ($section->sensitivity !== $part) {
                    continue;
                }

                $source = $isHealth ? $healthAnswers : $answers;
                $given = is_array($source[$sectionKey] ?? null) ? $source[$sectionKey] : [];
                $questions = [];

                foreach ($section->questions as $questionKey => $question) {
                    $options = [];
                    foreach ($question->choices as $choice) {
                        $options[$choice] = (string) __($definition->labelKey($sectionKey, $questionKey, $choice));
                    }

                    $value = $given[$questionKey] ?? null;
                    $shown = match (true) {
                        is_array($value) => implode(', ', array_map(fn (mixed $choice): string => is_string($choice) ? ($options[$choice] ?? $choice) : '', $value)),
                        is_string($value) => $options[$value] ?? $value,
                        default => '',
                    };

                    if ($editable || trim($shown) !== '') {
                        $questions[] = [
                            'name' => ($isHealth ? 'health' : 'questionnaire').".{$sectionKey}.{$questionKey}",
                            'label' => (string) __($definition->labelKey($sectionKey, $questionKey)),
                            'kind' => match ($question->kind) {
                                QuestionKind::Text => 'text',
                                QuestionKind::Choice => 'choice',
                                QuestionKind::MultiChoice => 'multi',
                            },
                            'options' => $options,
                            'shown' => $shown,
                        ];
                    }
                }

                if ($questions !== []) {
                    $sections[] = ['label' => (string) __($definition->labelKey($sectionKey)), 'questions' => $questions];
                }
            }

            $view[] = ['key' => $part->value, 'label' => (string) __(self::PART_LABELS[$part->value]), 'state' => $state, 'sections' => $sections];
        }

        return $view;
    }

    /**
     * The response's own fields to show: editable as fields (`questionnaireDetails.{field}`), or the filled ones
     * as label and value.
     *
     * @param  array<array-key, mixed>  $details
     * @return list<array{name: string, label: string, kind: string, shown: string}>
     */
    protected static function detailsView(array $details, bool $editable): array
    {
        $view = [];
        foreach (self::DETAIL_FIELDS as $field => $label) {
            $name = Str::camel($field);
            $value = $details[$name] ?? '';
            $shown = is_string($value) ? $value : '';

            if ($editable || $shown !== '') {
                $view[] = ['name' => 'questionnaireDetails.'.$name, 'label' => (string) __($label), 'kind' => $field === 'acknowledged_by' ? 'text' : 'date', 'shown' => $shown];
            }
        }

        return $view;
    }

    /**
     * The questionnaire as read-only rows (label and answer), for the add form's review.
     *
     * @param  list<array{key: string, label: string, state: string, sections: list<array{label: string, questions: list<array{name: string, label: string, kind: string, options: array<string, string>, shown: string}>}>}>  $view
     * @param  list<array{name: string, label: string, kind: string, shown: string}>  $details
     * @return list<array{label: string, value: string}>
     */
    protected static function questionnaireRows(array $view, array $details): array
    {
        $rows = [];
        foreach ($details as $detail) {
            $rows[] = ['label' => $detail['label'], 'value' => $detail['shown']];
        }
        foreach ($view as $part) {
            foreach ($part['sections'] as $section) {
                foreach ($section['questions'] as $question) {
                    $rows[] = ['label' => $question['label'], 'value' => $question['shown']];
                }
            }
        }

        return $rows;
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }
}
