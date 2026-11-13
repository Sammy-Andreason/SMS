<?php

declare(strict_types=1);

namespace App\Platform\Audit\Models;

use App\Platform\Audit\AuditVia;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\AuditEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of a school's audit log. Insert-only (the app role has no UPDATE or DELETE), written by AuditWriter.
 * subject_type is a morph-map alias; the subject is referenced by value, never by relation.
 *
 * @property string $id
 * @property string $school_id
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
#[Fillable(['occurred_at', 'actor_user_id', 'actor_role', 'via', 'request_id', 'action', 'subject_type', 'subject_id', 'before', 'after', 'reason', 'ip'])]
#[Classified(DataClass::Fact)]
#[UseFactory(AuditEventFactory::class)]
class AuditEvent extends Model
{
    /** @use HasFactory<AuditEventFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'audit_events';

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
