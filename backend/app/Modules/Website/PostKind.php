<?php

declare(strict_types=1);

namespace App\Modules\Website;

/**
 * What a News & Updates post is (the demo's tabs and chips): news, a notice, a circular or a job vacancy. Only a
 * vacancy has a job type and an apply-by date.
 */
enum PostKind: string
{
    case News = 'news';

    case Notice = 'notice';

    case Circular = 'circular';

    case Vacancy = 'vacancy';

    /** The kind's name, as its chip and the staff screens show it. */
    public function label(): string
    {
        return (string) __('website.post_kind.'.$this->value);
    }

    /** The demo's chip class for the kind: news solid, a vacancy its own colour, the rest plain. */
    public function chipClass(): string
    {
        return match ($this) {
            self::News => 'chip chip--solid',
            self::Vacancy => 'chip chip--vacancy',
            default => 'chip',
        };
    }
}
