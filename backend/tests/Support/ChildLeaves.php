<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\School\ClosureKind;
use App\Modules\School\Models\SchoolClosure;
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
 * The child leave tests' fixtures (ChildLeaveTest, ChildLeaveApiTest), on top of AttendanceSync::school(): the clock
 * is Wednesday 6 May 2026 in Thimphu; Choki, Tashi and Zeko are in V A, whose class facilitator is Karma.
 */
final class ChildLeaves
{
    /**
     * A guardian named $name (with $email, which their login is verified by) of $enrolment's student by a current
     * link; returns [guardian, user]. Call outside any school.
     *
     * @return array{Guardian, User}
     */
    public static function parentOf(School $school, Enrolment $enrolment, string $name = 'Sonam Lhamo', string $email = 'sonam@example.com'): array
    {
        $guardian = app(CurrentSchool::class)->run($school, function () use ($enrolment, $name, $email): Guardian {
            $guardian = Guardian::factory()->create(['name' => $name, 'email' => $email]);
            GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $enrolment->student_id]);

            return $guardian;
        });
        $identifier = Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}");

        return [$guardian, app(IdentityBinder::class)->onVerified($identifier)];
    }

    /** Gives $staff the name $name. */
    public static function named(School $school, Staff $staff, string $name): void
    {
        app(CurrentSchool::class)->run($school, fn () => $staff->forceFill(['name' => $name])->save());
    }

    /** A holiday in $school from $first to $last. */
    public static function holiday(School $school, string $first, ?string $last = null): void
    {
        app(CurrentSchool::class)->run($school, fn () => SchoolClosure::factory()->create([
            'kind' => ClosureKind::Holiday, 'first_day' => $first, 'last_day' => $last ?? $first,
        ]));
    }

    /**
     * A leave body.
     *
     * @return array<string, mixed>
     */
    public static function body(string $first, string $last, string $reason = 'sick', ?string $note = 'Fever since last night', ?string $id = null): array
    {
        return array_filter(['id' => $id, 'first_day' => $first, 'last_day' => $last, 'reason' => $reason, 'note' => $note], fn (mixed $v): bool => $v !== null);
    }

    /**
     * POSTs a leave request for $enrolment's student as $user.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    public static function ask(School $school, User $user, Enrolment|string $student, array $body): TestResponse
    {
        $studentId = $student instanceof Enrolment ? $student->student_id : $student;

        return self::as($user)->postJson("/api/v1/schools/{$school->id}/children/{$studentId}/leave-requests", $body);
    }

    /**
     * The asked request's id, asserting 201.
     *
     * @param  array<string, mixed>  $body
     */
    public static function asked(School $school, User $user, Enrolment $student, array $body): string
    {
        return self::id(self::ask($school, $user, $student, $body)->assertCreated());
    }

    /**
     * The `data.id` of an answer.
     *
     * @param  TestResponse<Response>  $response
     */
    public static function id(TestResponse $response): string
    {
        $id = $response->json('data.id');

        return is_string($id) ? $id : throw new LogicException('No id in the answer.');
    }

    /** @return TestResponse<Response> */
    public static function list(School $school, User $user, Enrolment|string $student): TestResponse
    {
        $studentId = $student instanceof Enrolment ? $student->student_id : $student;

        return self::as($user)->getJson("/api/v1/schools/{$school->id}/children/{$studentId}/leave-requests");
    }

    /** @return TestResponse<Response> */
    public static function cancel(School $school, User $user, Enrolment|string $student, string $requestId, ?string $key = null): TestResponse
    {
        $studentId = $student instanceof Enrolment ? $student->student_id : $student;

        return self::as($user)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid7())
            ->postJson("/api/v1/schools/{$school->id}/children/{$studentId}/leave-requests/{$requestId}/cancel");
    }

    /**
     * Accepts ($accept) or declines $requestId as $user.
     *
     * @return TestResponse<Response>
     */
    public static function answer(School $school, User $user, string $requestId, bool $accept, ?string $note = null, ?string $key = null): TestResponse
    {
        $verb = $accept ? 'accept' : 'decline';

        return self::as($user)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid7())
            ->postJson("/api/v1/schools/{$school->id}/attendance/leave-requests/{$requestId}/{$verb}", $note === null ? [] : ['note' => $note]);
    }

    /** @return TestResponse<Response> */
    public static function queue(School $school, User $user, string $status = 'waiting'): TestResponse
    {
        return self::as($user)->getJson("/api/v1/schools/{$school->id}/attendance/leave-requests?status={$status}");
    }

    /** The stored request $id, read in $school. */
    public static function stored(School $school, string $id): ChildLeaveRequest
    {
        return app(CurrentSchool::class)->run($school, fn (): ChildLeaveRequest => ChildLeaveRequest::query()->findOrFail($id));
    }

    /**
     * The inbox rows of $type in $school, as [recipient kind, recipient id, title, body].
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function inbox(School $school, string $type): array
    {
        return app(CurrentSchool::class)->run($school, fn (): array => array_values(InboxNotification::query()
            ->where('type', $type)
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (InboxNotification $n): array => [$n->recipient_kind->value, $n->recipient_id, $n->title, $n->body])
            ->all()));
    }

    private static function as(User $user): TestCase
    {
        Auth::forgetGuards();
        Sanctum::actingAs($user);
        app(CurrentSchool::class)->clear();
        $test = TestSuite::getInstance()->test;

        if (! $test instanceof TestCase) {
            throw new LogicException('Only inside a running test.');
        }

        // A header set for one call (Idempotency-Key) is not carried to the next.
        return $test->flushHeaders();
    }
}
