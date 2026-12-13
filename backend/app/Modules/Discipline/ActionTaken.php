<?php

declare(strict_types=1);

namespace App\Modules\Discipline;

/** What the school did about a discipline note: the prototype's five, labelled `discipline.action_taken.*`. */
enum ActionTaken: string
{
    case SpokenTo = 'spoken_to';
    case ParentsInformed = 'parents_informed';
    case Detention = 'detention';
    case Meeting = 'meeting';
    case SentToPrincipal = 'sent_to_principal';

    public function label(): string
    {
        return (string) __('discipline.action_taken.'.$this->value);
    }
}
