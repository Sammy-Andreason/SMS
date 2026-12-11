<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\EventType;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\PublishStatus;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Writes a website event (website plan W7): a new one as a draft, or $event as it is now. Title 1 to MAX_TITLE
 * characters; the first day; the last day (blank, or the first day itself: a one-day event, stored as none; never
 * before the first); the time as HH:MM (blank: all day); a place or short line up to MAX_PLACE ("By appointment");
 * the type; a short note up to MAX_NOTE. Saving a published event keeps it published: the change is live at once.
 *
 * The slug as a post's (SavePost): from the title, or `event-` and the id's first 8 characters for a title that gives
 * none, with `-2`, `-3` while the school has it taken; a draft takes a new one when its title changes, a published
 * event keeps its own; a race for the same slug is refused in words, as a post's (`title|website.events.slug_taken`).
 * Its photos and write-up are kept by their own Actions. Needs website.manage.
 */
final readonly class SaveEvent
{
    public const int MAX_TITLE = 150;

    public const int MAX_PLACE = 150;

    public const int MAX_NOTE = 300;

    /** A time typed as HH:MM, 00:00 to 23:59. */
    private const string TIME = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';

    /** The unique index on the school and the slug. */
    private const string SLUG_INDEX = 'website_events_school_id_slug_unique';

    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array{title: string, starts_on: string, ends_on: ?string, starts_at: ?string, place: ?string, type: string, note: ?string}  $input
     */
    public function handle(?WebsiteEvent $event, array $input): WebsiteEvent
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $title = FieldInput::requiredText($input['title'], new FieldError('title', 'website.events.title_required'), self::MAX_TITLE);
        $startsOn = FieldInput::requiredDate($input['starts_on'], new FieldError('starts_on', 'website.events.starts_on_invalid'));
        $endsOn = FieldInput::date($input['ends_on'], new FieldError('ends_on', 'website.events.ends_on_invalid'));
        if ($endsOn !== null && $endsOn < $startsOn) {
            throw new FieldError('ends_on', 'website.events.ends_before_start');
        }
        $startsAt = FieldInput::text($input['starts_at'], new FieldError('starts_at', 'website.events.starts_at_invalid'), 5);
        if ($startsAt !== null && preg_match(self::TIME, $startsAt) !== 1) {
            throw new FieldError('starts_at', 'website.events.starts_at_invalid');
        }
        $place = FieldInput::text($input['place'], new FieldError('place', 'website.events.place_too_long'), self::MAX_PLACE);
        $type = FieldInput::enum($input['type'], EventType::class, new FieldError('type', 'website.events.type_invalid'));
        $note = FieldInput::text($input['note'], new FieldError('note', 'website.events.note_too_long'), self::MAX_NOTE);

        try {
            return Transactions::run(function () use ($event, $title, $startsOn, $endsOn, $startsAt, $place, $type, $note): WebsiteEvent {
                $event ??= new WebsiteEvent;
                if (! $event->exists) {
                    $event->id = $event->newUniqueId();
                    $event->status = PublishStatus::Draft;
                }
                if (! $event->exists || (! $event->isPublished() && $event->title !== $title)) {
                    $event->slug = $this->slugFor($title, $event->id);
                }

                $event->fill([
                    'title' => $title,
                    'starts_on' => $startsOn,
                    'ends_on' => $endsOn === $startsOn ? null : $endsOn,
                    'starts_at' => $startsAt,
                    'place' => $place,
                    'type' => $type,
                    'note' => $note,
                ]);
                $event->save();

                return $event;
            });
        } catch (QueryException $e) {
            // Another one took the same address between the check and the save: save again for the next free one.
            throw Violation::is($e, self::SLUG_INDEX) ? new FieldError('title', 'website.events.slug_taken') : $e;
        }
    }

    /** The title's slug, or `event-` and the id's first 8 characters, with `-2`, `-3` while another event has it. */
    private function slugFor(string $title, string $id): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'event-'.substr($id, 0, 8);
        }

        $slug = $base;
        for ($n = 2; WebsiteEvent::query()->where('slug', $slug)->whereKeyNot($id)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
