<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

/** What a question's answer is: free text (at most FieldInput::MAX_LONG_TEXT), one choice, or any number of choices. */
enum QuestionKind: string
{
    case Text = 'text';
    case Choice = 'choice';
    case MultiChoice = 'multi_choice';

    /** How a form shows it: 'text', 'choice' or 'multi' (the questionnaire view's field kinds). */
    public function viewKind(): string
    {
        return match ($this) {
            self::Text => 'text',
            self::Choice => 'choice',
            self::MultiChoice => 'multi',
        };
    }
}
