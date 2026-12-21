<?php

declare(strict_types=1);

namespace App\Platform\Audit;

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Audit\Models\PlatformAuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use LogicException;

/**
 * Writes audit events. Actor, role, channel, request id and ip come from where the code is running, never from
 * the caller:
 *  - actor: the authenticated user; in a queued job, the user whose school request dispatched it (the user_id
 *    ResolveSchool puts in Context, which Laravel carries into the job); none in a command or a scheduled job, nor
 *    for work run as the system (AuditContext::asSystem(): no role either);
 *  - actor_role: the first role of the request's AccessContext, which is in Role case order, i.e. highest privilege first;
 *    `staff` for a person holding only custom school roles (a custom role's name can change, so it is not recorded);
 *  - via: job inside a queued job; support when the actor's only role in the school is Support; else api or web
 *    for a request (AssignRequestContext), console otherwise;
 *  - request_id: from Context (carried into jobs by Laravel); ip: the request's, for api and web only.
 *
 * record() writes the school's log under the current school (row-level security applies) and throws when no
 * school is set. Owner actions go to the global platform_audit_events through recordPlatform().
 */
class AuditWriter
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null, ?string $reason = null): AuditEvent
    {
        $school = app(CurrentSchool::class)->id() ?? throw MissingSchoolContext::make('writing audit_events');

        $subjectSchool = $subject?->getAttribute('school_id');
        if ($subjectSchool !== null && $subjectSchool !== $school) {
            throw new LogicException('An audit event cannot reference a subject of another school.');
        }

        // Created through the model so BelongsToSchool stamps school_id; the database checks it again.
        return AuditEvent::query()->create($this->fields($action, $subject, $before, $after, $reason));
    }

    /**
     * An owner action. $schoolId is the school it concerns, kept as a plain value.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function recordPlatform(string $action, ?string $schoolId = null, ?Model $subject = null, ?array $before = null, ?array $after = null, ?string $reason = null): PlatformAuditEvent
    {
        return PlatformAuditEvent::query()->create([
            ...$this->fields($action, $subject, $before, $after, $reason),
            'school_id_ref' => $schoolId,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array<string, mixed>
     */
    private function fields(string $action, ?Model $subject, ?array $before, ?array $after, ?string $reason): array
    {
        $access = AccessContext::current();
        $inJob = AuditContext::inJob();
        $channel = Context::getHidden(AuditContext::CHANNEL_KEY);
        $requestId = Context::get('request_id');
        // As the system (AuditContext::asSystem()): nobody's act, whoever's request or job it runs in.
        $system = AuditContext::isSystem();
        $access = $system ? null : $access;
        $user = $inJob || $system ? null : Auth::user();
        // In a job nobody is signed in: the actor is whoever's request dispatched it, carried in Context.
        $starter = $inJob && ! $system ? Context::get('user_id') : null;

        $via = match (true) {
            $inJob => AuditVia::Job,
            $access?->isSupportOnly() === true => AuditVia::Support,
            $channel === 'api' => AuditVia::Api,
            $channel === 'web' => AuditVia::Web,
            default => AuditVia::Console,
        };

        return [
            'occurred_at' => now(),
            'actor_user_id' => $user instanceof User ? $user->id : (is_string($starter) ? $starter : null),
            'actor_role' => $inJob ? null : $this->actorRole($access),
            'via' => $via,
            // The system's own act is not the request's that happened to set it off: no request id and no address.
            'request_id' => is_string($requestId) && ! $system ? $requestId : null,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'ip' => ! $inJob && ! $system && is_string($channel) ? request()->ip() : null,
        ];
    }

    /**
     * The first role (highest privilege first) when it is a staff role or support; else `staff` for someone acting
     * under custom school roles only (a parent here too included: their staff work is not a parent's); else the first
     * role (a parent or student).
     */
    private function actorRole(?AccessContext $access): ?string
    {
        if ($access === null) {
            return null;
        }

        $first = $access->roles[0] ?? null;
        if ($first !== null && ($first->isStaff() || $first === Role::Support)) {
            return $first->value;
        }

        return $access->isStaff() ? 'staff' : $first?->value;
    }
}
