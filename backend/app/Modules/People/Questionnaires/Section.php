<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

use InvalidArgumentException;

/** A section of a questionnaire: its questions share one sensitivity, which decides where answers are stored. */
final readonly class Section
{
    /** @var array<string, Question> by key, in order */
    public array $questions;

    /**
     * @param  list<Question>  $questions
     */
    public function __construct(
        public string $key,
        public Sensitivity $sensitivity,
        array $questions,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
            throw new InvalidArgumentException("A section key must be snake_case: [{$key}].");
        }

        $this->questions = self::byKey($questions, "Section [{$key}]");
    }

    /**
     * $items by their key, in order; a key given twice is a mistake in the definition.
     *
     * @template T of Section|Question
     *
     * @param  list<T>  $items
     * @return array<string, T>
     */
    public static function byKey(array $items, string $owner): array
    {
        $byKey = [];
        foreach ($items as $item) {
            if (isset($byKey[$item->key])) {
                throw new InvalidArgumentException("{$owner} has [{$item->key}] twice.");
            }

            $byKey[$item->key] = $item;
        }

        return $byKey;
    }

    public function question(string $key): ?Question
    {
        return $this->questions[$key] ?? null;
    }
}
