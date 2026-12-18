<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Pest\TestSuite;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The principal's app tests' calls. TodayTest, RemindRollCallTest and ApprovalsSummaryTest run on school() below
 * (AttendanceSync::school(): the clock is Wednesday 6 May 2026; V A is Karma's, V B is Pema's, Deki is the principal).
 * LeaveApprovalsApiTest runs on LeaveAsks::school() instead (Wednesday 10 March 2027; Karma asks, Pema is the
 * principal and Deki the school admin).
 */
final class OverviewApi
{
    /**
     * AttendanceSync::school() with names: Karma Dorji (V A), Pema Choden (V B) and Deki Yangzom (the principal).
     *
     * @return array{school: School, year: AcademicYear, five: SchoolClass, a: Section, b: Section, karma: User, pema: User, deki: User, karmaStaff: Staff, pemaStaff: Staff, dekiStaff: Staff, choki: Enrolment, tashi: Enrolment, zeko: Enrolment}
     */
    public static function school(): array
    {
        $f = AttendanceSync::school();
        $pemaStaff = ActsInSchool::staffOf($f['school'], 'pema@example.com');
        ChildLeaves::named($f['school'], $f['karmaStaff'], 'Karma Dorji');
        ChildLeaves::named($f['school'], $pemaStaff, 'Pema Choden');
        ChildLeaves::named($f['school'], $f['dekiStaff'], 'Deki Yangzom');

        return [...$f, 'pemaStaff' => $pemaStaff];
    }

    /**
     * A staff member of $school named $name whose only role is a custom one ticking exactly $permissions, signed up the
     * real way. Call outside any school and transaction.
     *
     * @param  list<string>  $permissions
     */
    public static function customRole(School $school, string $email, string $name, array $permissions): User
    {
        app(CurrentSchool::class)->run($school, function () use ($email, $name, $permissions): void {
            $role = SchoolRole::factory()->create(['name' => 'Custom '.$name]);
            foreach ($permissions as $permission) {
                SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => $permission, 'granted' => true]);
            }
            $staff = Staff::factory()->create(['email' => $email, 'name' => $name]);
            StaffRole::factory()->forRole($role)->create(['staff_id' => $staff->id]);
        });

        return app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}"));
    }

    /** @return TestResponse<Response> */
    public static function today(School $school, User $user): TestResponse
    {
        return self::as($user)->getJson("/api/v1/schools/{$school->id}/overview/today");
    }

    /** @return TestResponse<Response> */
    public static function remind(School $school, User $user, ?string $key = null): TestResponse
    {
        return self::as($user)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid7())
            ->postJson("/api/v1/schools/{$school->id}/overview/roll-call/remind");
    }

    /** @return TestResponse<Response> */
    public static function approvals(School $school, User $user): TestResponse
    {
        return self::as($user)->getJson("/api/v1/schools/{$school->id}/overview/approvals");
    }

    /** @return TestResponse<Response> */
    public static function leaveRequests(School $school, User $user, ?string $status = null): TestResponse
    {
        $query = $status === null ? '' : "?status={$status}";

        return self::as($user)->getJson("/api/v1/schools/{$school->id}/overview/leave-requests{$query}");
    }

    /** @return TestResponse<Response> */
    public static function leaveRequest(School $school, User $user, string $requestId): TestResponse
    {
        return self::as($user)->getJson("/api/v1/schools/{$school->id}/overview/leave-requests/show?id=".urlencode($requestId));
    }

    /**
     * $user approves ($approve) or rejects $requestId (sent as `request_id`) with $body, under $key (a new one when null).
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    public static function decideLeave(School $school, User $user, string $requestId, bool $approve, array $body = [], ?string $key = null): TestResponse
    {
        $verb = $approve ? 'approve' : 'reject';

        return self::as($user)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid7())
            ->postJson("/api/v1/schools/{$school->id}/overview/leave-requests/{$verb}", ['request_id' => $requestId, ...$body]);
    }

    /** A new section of $like's year and class named $name, with $facilitator (or none) as its class facilitator. */
    public static function section(School $school, Section $like, string $name, ?Staff $facilitator): Section
    {
        return app(CurrentSchool::class)->run($school, fn (): Section => Section::factory()->create([
            'academic_year_id' => $like->academic_year_id, 'class_id' => $like->class_id, 'name' => $name,
            'class_facilitator_staff_id' => $facilitator?->id,
        ]));
    }

    /**
     * The roll-call reminders told in $school, as [staff id, title, body, target kind, target id], in order.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string|null}>
     */
    public static function notices(School $school): array
    {
        return app(CurrentSchool::class)->run($school, fn (): array => array_values(InboxNotification::query()
            ->where('type', 'overview.roll_call_reminder')
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (InboxNotification $n): array => [$n->recipient_id, $n->title, $n->body, $n->target_kind, $n->target_id])
            ->all()));
    }

    private static function as(User $user): TestCase
    {
        Auth::forgetGuards();
        Sanctum::actingAs($user);
        app(CurrentSchool::class)->clear();
        // Each call is a new request, as in production: what one request remembered (ApprovalQueues' counts) is gone.
        app()->forgetScopedInstances();
        $test = TestSuite::getInstance()->test;

        if (! $test instanceof TestCase) {
            throw new LogicException('Only inside a running test.');
        }

        // A header set for one call (Idempotency-Key) is not carried to the next.
        return $test->flushHeaders();
    }
}
