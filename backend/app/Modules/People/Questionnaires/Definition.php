<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

/**
 * A versioned questionnaire, defined in code (ARCHITECTURE 3.15): sections of questions, each section tagged by
 * sensitivity. A student's answers to it are a StudentQuestionnaire whose `definition` is key(); a changed form is a
 * new definition with a new key, so stored answers always match the definition they were given against. A
 * per-school form builder is Stage 5 (Admissions).
 *
 * Labels: `{labelPrefix()}.{section}` for a section, `{...}.{section}.{question}` for a question and
 * `{...}.{section}.{question}.{choice}` for a choice (labelKey), all in lang/en.json.
 */
abstract class Definition
{
    /** Every definition, by class, oldest first. The last is current(). */
    private const array ALL = [Nps2027::class];

    /** @var array<string, self> one instance per class, so each definition is built once per process */
    private static array $instances = [];

    /** @var array<string, Section>|null */
    private ?array $sectionsByKey = null;

    /** Stable and versioned, e.g. `nps-2027`; stored on every response. */
    abstract public function key(): string;

    /** The lang key prefix of this definition's labels. */
    abstract public function labelPrefix(): string;

    /**
     * @return list<Section>
     */
    abstract protected function define(): array;

    /**
     * Where this definition keeps the admission form's allergy note, as [section, question] (a Health section), or
     * null when it has none. Student::has_allergy_note follows that answer.
     *
     * @return array{0: string, 1: string}|null
     */
    public function allergyQuestion(): ?array
    {
        return null;
    }

    /**
     * @return array<string, Section> by key, in order
     */
    public function sections(): array
    {
        $this->sectionsByKey ??= Section::byKey($this->define(), "Definition [{$this->key()}]");

        return $this->sectionsByKey;
    }

    public function section(string $key): ?Section
    {
        return $this->sections()[$key] ?? null;
    }

    /** A label key: the section's, a question's, or a choice's. */
    public function labelKey(string $section, ?string $question = null, ?string $choice = null): string
    {
        return implode('.', array_filter([$this->labelPrefix(), $section, $question, $choice], fn (?string $part): bool => $part !== null));
    }

    /**
     * Every label key the definition uses (a test checks each is in lang/en.json).
     *
     * @return list<string>
     */
    public function labelKeys(): array
    {
        $keys = [];
        foreach ($this->sections() as $section) {
            $keys[] = $this->labelKey($section->key);
            foreach ($section->questions as $question) {
                $keys[] = $this->labelKey($section->key, $question->key);
                foreach ($question->choices as $choice) {
                    $keys[] = $this->labelKey($section->key, $question->key, $choice);
                }
            }
        }

        return $keys;
    }

    /** The definition stored under $key, or null when there is none. */
    public static function find(string $key): ?self
    {
        foreach (self::all() as $definition) {
            if ($definition->key() === $key) {
                return $definition;
            }
        }

        return null;
    }

    /** The definition new answers are given against (the admission form's allergies go here). */
    public static function current(): self
    {
        $all = self::all();

        return $all[count($all) - 1];
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return array_map(fn (string $class): self => self::$instances[$class] ??= new $class, self::ALL);
    }
}
