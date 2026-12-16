<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Leave\Actions\ApproveLeave;
use App\Modules\Leave\Actions\AskLeave;
use App\Modules\Leave\Actions\RejectLeave;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\Role;
use App\Platform\Http\Problem;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Closure;
use LogicException;

/**
 * The leave request tests' school (Stage 2 part 2 L4): academic years 2027 (15 February to 15 December, current) and
 * 2028 (14 February to 15 December); Karma Dorji (a facilitator) who asks, Pema Choden (the principal) and Deki Wangmo
 * (the school admin) who decide; this leave year (2027) granted by Grant now. Needs a test clock in leave year 2027.
 */
final readonly class LeaveAsks
{
    private function __construct(
        public School $school,
        public User $karma,
        public Staff $karmaStaff,
        public User $principal,
        public Staff $principalStaff,
        public User $admin,
        public Staff $adminStaff,
    ) {}

    /** Call outside any school; leaves Karma signed in. With $grant false, the school has never pressed Grant now. */
    public static function school(bool $grant = true): self
    {
        $school = School::factory()->create();
        $karma = ActsInSchool::userWithRole($school, Role::Facilitator, 'karma@example.com');
        $principal = ActsInSchool::userWithRole($school, Role::Principal, 'pema@example.com');
        $admin = ActsInSchool::userWithRole($school, Role::SchoolAdmin, 'deki@example.com');
        app(CurrentSchool::class)->run($school, function (): void {
            AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-02-15', 'ends_on' => '2027-12-15']);
            AcademicYear::factory()->create(['name' => '2028', 'starts_on' => '2028-02-14', 'ends_on' => '2028-12-15']);
        });

        $f = new self(
            $school,
            $karma, ActsInSchool::staffOf($school, 'karma@example.com'),
            $principal, ActsInSchool::staffOf($school, 'pema@example.com'),
            $admin, ActsInSchool::staffOf($school, 'deki@example.com'),
        );
        ChildLeaves::named($school, $f->karmaStaff, 'Karma Dorji');
        ChildLeaves::named($school, $f->principalStaff, 'Pema Choden');
        ChildLeaves::named($school, $f->adminStaff, 'Deki Wangmo');

        if ($grant) {
            ActsInSchool::signedIn($school, $admin);
            LeaveLedgers::grantNow();
        }
        ActsInSchool::signedIn($school, $karma);

        return $f;
    }

    /**
     * $user asks, through the Action: casual leave on Monday 15 to Wednesday 17 March 2027 for a family wedding,
     * unless $input says otherwise (`type` names a starting type by its key). Leaves $user signed in.
     *
     * @param  array<string, mixed>  $input
     */
    public function ask(User $user, array $input = []): LeaveRequest
    {
        ActsInSchool::signedIn($this->school, $user);

        $type = $input['type'] ?? LeaveSystemKey::Casual;
        unset($input['type']);

        return app(AskLeave::class)->handle([
            'leave_type_id' => $type instanceof LeaveSystemKey ? LeaveLedgers::type($type)->id : $type,
            'from_date' => '2027-03-15',
            'to_date' => '2027-03-17',
            'reason' => 'A family wedding',
            ...$input,
        ]);
    }

    /** $user approves $request through ApproveLeave, with $note; leaves $user signed in. */
    public function approve(User $user, LeaveRequest $request, ?string $note = null): LeaveRequest
    {
        ActsInSchool::signedIn($this->school, $user);
        app(ApproveLeave::class)->handle($request, $note);

        return $request->refresh();
    }

    /** $user rejects $request through RejectLeave, with $reason; leaves $user signed in. */
    public function reject(User $user, LeaveRequest $request, string $reason = 'We are short of staff that week'): LeaveRequest
    {
        ActsInSchool::signedIn($this->school, $user);
        app(RejectLeave::class)->handle($request, $reason);

        return $request->refresh();
    }

    /**
     * The problem $act throws: its status, code and detail as the API renders them.
     *
     * @return array{int, string, string}
     */
    public static function refusal(Closure $act): array
    {
        try {
            $act();
        } catch (Problem $e) {
            return [$e->getStatusCode(), $e->problemCode, (string) __($e->problemCode, $e->replace)];
        }

        throw new LogicException('Nothing was refused.');
    }
}
