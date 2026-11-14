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

        $byKey = [];
        foreach ($questions as $question) {
            if (isset($byKey[$question->key])) {
                throw new InvalidArgumentException("Section [{$key}] has question [{$question->key}] twice.");
            }

            $byKey[$question->key] = $question;
        }

        $this->questions = $byKey;
    }

    public function question(string $key): ?Question
    {
        return $this->questions[$key] ?? null;
    }
}
