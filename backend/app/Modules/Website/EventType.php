<?php

declare(strict_types=1);

namespace App\Modules\Website;

/** What kind of event a website event is (the demo's calendar colours): a school event, for parents, academic or a holiday. */
enum EventType: string
{
    case School = 'school';

    case Parents = 'parents';

    case Academic = 'academic';

    case Holiday = 'holiday';

    public function label(): string
    {
        return (string) __('website.event_type.'.$this->value);
    }
}
