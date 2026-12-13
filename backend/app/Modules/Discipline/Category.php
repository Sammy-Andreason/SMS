<?php

declare(strict_types=1);

namespace App\Modules\Discipline;

/** What a discipline note is about: the prototype's ten (S36), stored as keys, labelled `discipline.category.*`. */
enum Category: string
{
    case Late = 'late';
    case Uniform = 'uniform';
    case Homework = 'homework';
    case Disturbing = 'disturbing';
    case Disrespect = 'disrespect';
    case Hurting = 'hurting';
    case Bullying = 'bullying';
    case Damage = 'damage';
    case Phone = 'phone';
    case Other = 'other';

    public function label(): string
    {
        return (string) __('discipline.category.'.$this->value);
    }
}
