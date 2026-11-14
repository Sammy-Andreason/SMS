<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

/** What a question's answer is. */
enum QuestionKind: string
{
    /** Free text, at most Question::TEXT_MAX characters. */
    case Text = 'text';

    /** One of the question's choices. */
    case Choice = 'choice';

    /** Any number of the question's choices. */
    case MultiChoice = 'multi_choice';
}
