<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

use InvalidArgumentException;

/**
 * One question of a questionnaire section. Its label is `{definition label prefix}.{section}.{key}` and each
 * choice's `{that}.{choice}` (Definition::labelKey), all in lang/en.json.
 */
final readonly class Question
{
    /** The longest free-text answer stored. */
    public const int TEXT_MAX = 2000;

    /** The answers of a yes/no question. */
    public const array YES_NO = ['yes', 'no'];

    /** Yes, no, or the family would rather discuss it with the school in private. */
    public const array YES_NO_DISCUSS = ['yes', 'no', 'discuss'];

    /** Yes, no, or possibly. */
    public const array YES_NO_POSSIBLY = ['yes', 'no', 'possibly'];

    /**
     * @param  list<string>  $choices  empty for a text question
     */
    private function __construct(
        public string $key,
        public QuestionKind $kind,
        public array $choices,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
            throw new InvalidArgumentException("A question key must be snake_case: [{$key}].");
        }

        if (($kind === QuestionKind::Text) !== ($choices === [])) {
            throw new InvalidArgumentException("Question [{$key}]: only a choice question has choices.");
        }
    }

    public static function text(string $key): self
    {
        return new self($key, QuestionKind::Text, []);
    }

    /**
     * @param  list<string>  $choices
     */
    public static function choice(string $key, array $choices): self
    {
        return new self($key, QuestionKind::Choice, $choices);
    }

    /**
     * @param  list<string>  $choices
     */
    public static function multiChoice(string $key, array $choices): self
    {
        return new self($key, QuestionKind::MultiChoice, $choices);
    }
}
