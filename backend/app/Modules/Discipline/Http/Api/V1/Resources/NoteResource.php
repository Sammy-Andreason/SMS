<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Http\Api\V1\Resources;

use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\Discipline\Queries\NoteVisibility;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One discipline note, for the staff, parent and student apps. Not wrapped in `data`. `read_by_parents_at` is when a
 * guardian acknowledged it (null while not yet read); `withdrawn` and `withdraw_reason` show a withdrawal. The names
 * come from NoteVisibility::withNames(), or are read here for a note loaded without them.
 *
 * @property DisciplineNote $resource
 */
final class NoteResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array{id: string, student_id: string, student_name: string, author_staff_id: string, author_name: string, day: string, category: string, category_label: string, what_happened: string, action_taken: string, action_taken_label: string, severity: string, read_by_parents_at: string|null, parent_reply: string|null, withdrawn: bool, withdrawn_at: string|null, withdraw_reason: string|null, created_at: string}
     */
    public function toArray(Request $request): array
    {
        $note = $this->resource;
        $studentName = $note->getAttribute('student_name');
        $authorName = $note->getAttribute('author_name');
        if (! is_string($studentName) || ! is_string($authorName)) {
            $named = NoteVisibility::withNames(DisciplineNote::query())->findOrFail($note->id);
            $studentName = $named->getAttribute('student_name');
            $authorName = $named->getAttribute('author_name');
        }

        return [
            'id' => $note->id,
            'student_id' => $note->student_id,
            'student_name' => is_string($studentName) ? $studentName : '',
            'author_staff_id' => $note->author_staff_id,
            'author_name' => is_string($authorName) ? $authorName : '',
            'day' => $note->day->toDateString(),
            'category' => $note->category->value,
            'category_label' => $note->category->label(),
            'what_happened' => $note->what_happened,
            'action_taken' => $note->action_taken->value,
            'action_taken_label' => $note->action_taken->label(),
            'severity' => $note->severity->value,
            'read_by_parents_at' => $note->acknowledged_at?->toIso8601String(),
            'parent_reply' => $note->parent_reply,
            'withdrawn' => $note->isWithdrawn(),
            'withdrawn_at' => $note->withdrawn_at?->toIso8601String(),
            'withdraw_reason' => $note->withdraw_reason,
            'created_at' => $note->created_at->toIso8601String(),
        ];
    }
}
