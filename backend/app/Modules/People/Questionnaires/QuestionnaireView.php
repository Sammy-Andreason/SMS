<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

use App\Modules\People\Models\StudentQuestionnaire;
use DateTimeInterface;
use Illuminate\Support\Str;

/**
 * The student's questionnaire as the screens hold and show it (ARCHITECTURE 3.15, O21), built from the current
 * definition and the parts a viewer may see (never from the screen's state): the form state, SaveQuestionnaire's
 * payload from it, the field names its refusals go to, and the parts to show or read. Who may see which part is
 * the screens' (QuestionnaireParts).
 *
 * @phpstan-type QuestionView array{name: string, label: string, kind: string, options: array<string, string>, shown: string}
 * @phpstan-type SectionView array{label: string, questions: list<QuestionView>}
 * @phpstan-type PartView array{key: string, label: string, state: string, sections: list<SectionView>}
 * @phpstan-type DetailView array{name: string, label: string, kind: string, shown: string}
 */
final class QuestionnaireView
{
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
     * The answers of $parts' sections as form state: every question, its stored answer or blank ('' or []).
     *
     * @param  list<Sensitivity>  $parts
     * @param  array<array-key, mixed>  $stored  section => question => answer
     * @return array<string, array<string, string|list<string>>>
     */
    public static function state(array $parts, array $stored = []): array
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
    public static function onlyParts(array $state, array $parts): array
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
     * The response's own fields as form state (camelCase keys).
     *
     * @return array<string, string>
     */
    public static function detailState(?StudentQuestionnaire $response): array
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
    public static function payload(array $answers, array $health, array $parts, bool $blanks): array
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
    public static function detailsPayload(array $details, bool $blanks): array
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
    public static function fieldNames(): array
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
     * @return list<PartView>
     */
    public static function view(array $parts, array $answers, ?string $health, array $healthAnswers, bool $editable): array
    {
        $view = [];

        foreach ([Sensitivity::Health, Sensitivity::Partnership, Sensitivity::Profile] as $part) {
            $isHealth = $part === Sensitivity::Health;
            if ($isHealth ? $health !== null : in_array($part, $parts, true)) {
                $view[] = self::part($part, $isHealth ? (string) $health : 'open', $isHealth ? $healthAnswers : $answers, $editable);
            }
        }

        return $view;
    }

    /**
     * The response's own fields to show: editable as fields (`questionnaireDetails.{field}`), or the filled ones
     * as label and value.
     *
     * @param  array<array-key, mixed>  $details
     * @return list<DetailView>
     */
    public static function detailsView(array $details, bool $editable): array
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
     * @param  list<PartView>  $view
     * @param  list<DetailView>  $details
     * @return list<array{label: string, value: string}>
     */
    public static function rows(array $view, array $details): array
    {
        $questions = collect($view)
            ->flatMap(fn (array $part): array => $part['sections'])
            ->flatMap(fn (array $section): array => $section['questions']);

        return [...array_map(self::row(...), $details), ...$questions->map(self::row(...))->values()->all()];
    }

    /**
     * @param  array{label: string, shown: string}  $item  a question or a detail to read
     * @return array{label: string, value: string}
     */
    private static function row(array $item): array
    {
        return ['label' => $item['label'], 'value' => $item['shown']];
    }

    /**
     * One part: its sections only while it is open ('closed' shows just its open button).
     *
     * @param  array<array-key, mixed>  $answers  the part's answers, section => question => answer
     * @return PartView
     */
    private static function part(Sensitivity $part, string $state, array $answers, bool $editable): array
    {
        $sections = [];

        foreach ($state === 'open' ? Definition::current()->sections() : [] as $sectionKey => $section) {
            if ($section->sensitivity === $part) {
                $given = is_array($answers[$sectionKey] ?? null) ? $answers[$sectionKey] : [];
                $shown = self::section($section, $given, $part === Sensitivity::Health ? 'health' : 'questionnaire', $editable);
                if ($shown !== null) {
                    $sections[] = $shown;
                }
            }
        }

        return ['key' => $part->value, 'label' => (string) __(self::PART_LABELS[$part->value]), 'state' => $state, 'sections' => $sections];
    }

    /**
     * One section's questions (read only: the answered ones), or null when none is left to show.
     *
     * @param  array<array-key, mixed>  $given  question => answer
     * @return SectionView|null
     */
    private static function section(Section $section, array $given, string $state, bool $editable): ?array
    {
        $questions = [];
        foreach ($section->questions as $questionKey => $question) {
            $shown = self::question($section->key, $question, $given[$questionKey] ?? null, $state, $editable);
            if ($shown !== null) {
                $questions[] = $shown;
            }
        }

        return $questions === [] ? null : ['label' => (string) __(Definition::current()->labelKey($section->key)), 'questions' => $questions];
    }

    /**
     * One question as a field (editable) or as label and answer (read only; null when unanswered). The choices'
     * labels are built only for a question that is shown.
     *
     * @return QuestionView|null
     */
    private static function question(string $sectionKey, Question $question, mixed $value, string $state, bool $editable): ?array
    {
        if (! $editable && self::isBlank($value)) {
            return null;
        }

        $definition = Definition::current();
        $options = [];
        foreach ($question->choices as $choice) {
            $options[$choice] = (string) __($definition->labelKey($sectionKey, $question->key, $choice));
        }

        $shown = match (true) {
            is_array($value) => implode(', ', array_map(fn (mixed $choice): string => is_string($choice) ? ($options[$choice] ?? $choice) : '', $value)),
            is_string($value) => $options[$value] ?? $value,
            default => '',
        };

        if (! $editable && trim($shown) === '') {
            return null;
        }

        return [
            'name' => "{$state}.{$sectionKey}.{$question->key}",
            'label' => (string) __($definition->labelKey($sectionKey, $question->key)),
            'kind' => $question->kind->viewKind(),
            'options' => $options,
            'shown' => $shown,
        ];
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }
}
