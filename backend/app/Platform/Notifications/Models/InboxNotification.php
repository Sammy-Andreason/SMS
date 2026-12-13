<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Models;

use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\InboxNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One notice in a recipient record's app inbox (table `notifications`). Written by Notifier::notify(), read and marked
 * read by the inbox API (A8), deleted by PruneInbox after 90 days. Draft, not audited (S12): the facts it announced
 * live in their own tables.
 *
 * @property string $id
 * @property string $school_id
 * @property string $type a registered notification type, `module.name`
 * @property SubjectKind $recipient_kind
 * @property string $recipient_id the guardian, staff or student record
 * @property string $title may name the child; never pushed
 * @property string $body
 * @property string $target_kind what the app opens (`attendance.day`, ...)
 * @property string|null $target_id
 * @property string|null $student_id
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 */
#[Fillable(['type', 'recipient_kind', 'recipient_id', 'title', 'body', 'target_kind', 'target_id', 'student_id', 'read_at', 'created_at', 'updated_at'])]
#[Classified(DataClass::Draft)]
#[UseFactory(InboxNotificationFactory::class)]
class InboxNotification extends Model
{
    /** @use HasFactory<InboxNotificationFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'notifications';

    /**
     * The rows addressed to a record $access is bound to in the current school: its guardian records that are a
     * parent here, its staff record and its student record. The only way the inbox API reads or marks rows (Review
     * Focus 4): never another family's, and nothing at all for an access bound to no record (support).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function addressedTo(Builder $query, AccessContext $access): void
    {
        $records = [];
        foreach ($access->guardianIds as $id) {
            $records[] = [SubjectKind::Guardian, $id];
        }
        if ($access->staffId !== null) {
            $records[] = [SubjectKind::Staff, $access->staffId];
        }
        if ($access->studentId !== null) {
            $records[] = [SubjectKind::Student, $access->studentId];
        }

        if ($records === []) {
            $query->whereRaw('false');

            return;
        }

        $query->where(function (Builder $any) use ($records): void {
            foreach ($records as [$kind, $id]) {
                $any->orWhere(fn (Builder $one) => $one->where('recipient_kind', $kind)->where('recipient_id', $id));
            }
        });
    }

    /**
     * The rows not read yet.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unread(Builder $query): void
    {
        $query->whereNull('read_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'recipient_kind' => SubjectKind::class,
            'read_at' => 'datetime',
        ];
    }
}
