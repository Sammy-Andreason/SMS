<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Push;

/**
 * What a push carries, and all it carries (S9, the push privacy anti-goal): the notification type, the school and the
 * record the app opens, and a fixed title and body. Never a name, a mark, an amount or a note: the app reads those
 * from the inbox once it is open.
 */
final readonly class PushMessage
{
    public function __construct(public string $type, public string $schoolId, public ?string $recordId) {}

    /**
     * The message's `data`. FCM takes string values only, so a missing record is sent as ''.
     *
     * @return array{type: string, school_id: string, record_id: string}
     */
    public function data(): array
    {
        return ['type' => $this->type, 'school_id' => $this->schoolId, 'record_id' => $this->recordId ?? ''];
    }

    /**
     * The message's `notification`: the same fixed words for every notice.
     *
     * @return array{title: string, body: string}
     */
    public function notification(): array
    {
        return ['title' => __('push.generic.title'), 'body' => __('push.generic.body')];
    }
}
