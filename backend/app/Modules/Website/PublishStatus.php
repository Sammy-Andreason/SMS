<?php

declare(strict_types=1);

namespace App\Modules\Website;

/** Whether a website item (an event, a post) is a draft, seen only in the staff preview, or published for visitors. */
enum PublishStatus: string
{
    case Draft = 'draft';

    case Published = 'published';

    public function label(): string
    {
        return (string) __('website.status.'.$this->value);
    }
}
