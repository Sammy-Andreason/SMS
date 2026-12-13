<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Http;

use App\Platform\Notifications\Models\InboxNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One notice of the app inbox. `target_kind` and `target_id` say what the app opens; `student_id` names the child
 * the notice is about, when it is about one.
 *
 * @property InboxNotification $resource
 */
final class InboxResource extends JsonResource
{
    /**
     * @return array{id: string, type: string, title: string, body: string, target_kind: string, target_id: string|null, student_id: string|null, read: bool, created_at: string}
     */
    public function toArray(Request $request): array
    {
        $notice = $this->resource;

        return [
            'id' => $notice->id,
            'type' => $notice->type,
            'title' => $notice->title,
            'body' => $notice->body,
            'target_kind' => $notice->target_kind,
            'target_id' => $notice->target_id,
            'student_id' => $notice->student_id,
            'read' => $notice->read_at !== null,
            'created_at' => $notice->created_at->toIso8601ZuluString(),
        ];
    }
}
