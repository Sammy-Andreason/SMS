<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Text\SafeText;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use InvalidArgumentException;

/**
 * Keeps an event's write-up (website plan W7): a few paragraphs on how it went, shown with its photos once it is past,
 * in the safe text format (SafeText::fromSource; refused in words on `write_up`). Blank takes it off. On a published
 * event the change is live at once. Needs website.manage.
 */
final readonly class SaveEventWriteUp
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(WebsiteEvent $event, string $source): WebsiteEvent
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        if (trim($source) === '') {
            $event->fill(['write_up_source' => null, 'write_up_html' => null])->save();

            return $event;
        }

        try {
            $text = SafeText::fromSource($source);
        } catch (InvalidArgumentException) {
            throw new FieldError('write_up', 'website.events.write_up_invalid');
        }

        $event->fill(['write_up_source' => $text->source, 'write_up_html' => $text->html])->save();

        return $event;
    }
}
