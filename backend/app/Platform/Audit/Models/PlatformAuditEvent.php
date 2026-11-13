<?php

declare(strict_types=1);

namespace App\Platform\Audit\Models;

use App\Platform\Audit\AuditVia;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One owner (platform) action. Global table, insert-only; school_id_ref is a plain value, not a relation.
 *
 * @property string $id
 * @property string|null $school_id_ref
 * @property Carbon $occurred_at
 * @property string|null $actor_user_id
 * @property string|null $actor_role
 * @property AuditVia $via
 * @property string|null $request_id
 * @property string $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property string|null $reason
 */
#[Fillable(['school_id_ref', 'occurred_at', 'actor_user_id', 'actor_role', 'via', 'request_id', 'action', 'subject_type', 'subject_id', 'before', 'after', 'reason', 'ip'])]
class PlatformAuditEvent extends Model
{
    use HasUuids;

    protected $table = 'platform_audit_events';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'via' => AuditVia::class,
            'before' => 'array',
            'after' => 'array',
        ];
    }
}
