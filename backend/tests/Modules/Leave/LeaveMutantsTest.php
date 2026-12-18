<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\ApproveLeave;
use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\Actions\AskLeave;
use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\Actions\GrantLeaveYear;
use App\Modules\Leave\Actions\RejectLeave;
use App\Modules\Leave\Actions\RestoreLeaveType;
use App\Modules\Leave\Actions\SaveLeaveType;
use App\Modules\Leave\Actions\SaveLeaveYearStart;
use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\Queries\LeaveApprovalsQuery;
use App\Modules\Leave\Queries\LeaveOverlaps;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\Leave\Support\DeciderNames;
use App\Modules\Leave\Support\LeaveApprovalsService;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\LeaveYear;
use App\Modules\Leave\Support\StartingLeaveTypes;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Database\NotInTransaction;
use App\Platform\Database\Transactions;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;

/*
 * What the Phase L mutation run showed no test held (phase-L-gates.md). The clock is Wednesday 10 March 2027, 10:00 in
 * Thimphu: leave year 2027 (the January start). Karma Dorji asks; Pema Choden (principal) and Deki Wangmo (school
 * admin) decide.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    Model::preventLazyLoading(false);
    ActsInSchool::none();
});

/** Nobody signed in and no school: as a job or the console with nothing bound. */
function leaveNobody(): void
{
    app()->forgetInstance(AccessContext::class);
    Auth::forgetGuards();
    app(CurrentSchool::class)->clear();
}

it('needs a school for every leave Action before it asks who is acting', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);
    $type = LeaveLedgers::type(LeaveSystemKey::Casual);
    leaveNobody();

    // With no school and nobody signed in, each refuses for the school, not for the missing access.
    expect(fn () => app(AdjustLeaveBalance::class)->handle($f->karmaStaff, $type, 1.0, 'note'))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(ApproveLeave::class)->handle($request, null))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(RejectLeave::class)->handle($request, 'No'))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(CancelLeave::class)->handle($request))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(ArchiveLeaveType::class)->handle($type))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(RestoreLeaveType::class)->handle($type))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(AskLeave::class)->handle([]))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(CheckIn::class)->handle())->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(GrantLeaveYear::class)->handle())->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(SaveLeaveType::class)->handle(null, []))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(SaveLeaveYearStart::class)->handle(7))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(StartingLeaveTypes::class)->seedIfNone())->toThrow(MissingSchoolContext::class);
});

it('lets only a holder of leave.types.manage grant or move the leave year start', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->karma);

    // Month 13 would be refused as a field: the refusal for the permission comes first, before the input is read.
    expect(fn () => app(GrantLeaveYear::class)->handle())->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveLeaveYearStart::class)->handle(13))->toThrow(AuthorizationException::class)
        ->and(LeaveYearOpening::query()->exists())->toBeFalse()
        ->and(app(Settings::class)->fresh(LeavePolicies::START_MONTH)->int(LeavePolicies::START_MONTH))->toBe(1);
});

it('takes the leave year start of December, and nothing past it', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);

    app(SaveLeaveYearStart::class)->handle(12);
    expect(app(Settings::class)->fresh(LeavePolicies::START_MONTH)->int(LeavePolicies::START_MONTH))->toBe(12)
        ->and(refusedWith(fn () => app(SaveLeaveYearStart::class)->handle(13)))->toBe('year_start_month|leave.year_start.invalid')
        ->and(refusedWith(fn () => app(SaveLeaveYearStart::class)->handle(0)))->toBe('year_start_month|leave.year_start.invalid');
});

it('adjusts by the largest number of days and the longest note, and adds half a day below the waiting days', function (): void {
    $f = LeaveAsks::school();
    // 3 days wait; 8 more were taken past the balance (as no Action allows): 2 left, below the 3 waiting.
    $f->ask($f->karma);
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::takeOverBalance(LeaveLedgers::waiting($f->karmaStaff, LeaveSystemKey::Casual, '2027-04-05', '2027-04-14', 8, 2027));
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    $adjust = fn (float $days, string $note = 'Correction') => app(AdjustLeaveBalance::class)->handle($f->karmaStaff, $casual, $days, $note);

    // Half a day added still goes (T136), though the balance stays below the waiting days.
    $adjust(0.5);
    expect(LeaveLedgers::balance($f->karmaStaff, $casual, 2027)->balance)->toBe(2.5);

    // 366 days and a 200-character note are the most allowed.
    $adjust(366.0, str_repeat('a', AdjustLeaveBalance::MAX_NOTE));
    expect(LeaveLedgers::balance($f->karmaStaff, $casual, 2027)->balance)->toBe(368.5)
        ->and(refusedWith(fn () => $adjust(366.5)))->toBe('days|leave.adjust.days_invalid')
        ->and(refusedWith(fn () => $adjust(1.0, str_repeat('a', AdjustLeaveBalance::MAX_NOTE + 1))))->toBe('note|leave.adjust.note_required');
});

it('tells the decider a negative balance as 0 days left', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15']);
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::takeOverBalance(LeaveLedgers::waiting($f->karmaStaff, LeaveSystemKey::Casual, '2027-04-05', '2027-04-20', 12, 2027));
    expect(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027)->balance)->toBe(-2.0);

    expect(LeaveAsks::refusal(fn () => $f->approve($f->principal, $request)))
        ->toBe([409, 'leave.request.over_balance', 'This is 1 day, but Karma Dorji has 0 days of casual leave left.']);
});

it('clears a check-in time left on an office mark when the approval marks today as leave', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma, ['from_date' => '2027-03-10', 'to_date' => '2027-03-10']);
    StaffAttendanceDay::factory()->create([
        'staff_id' => $f->karmaStaff->id, 'date' => '2027-03-10', 'status' => StaffDayStatus::Absent, 'source' => StaffDaySource::Office,
        'checked_in_at' => '2027-03-10 02:00:00', 'marked_by_user_id' => $f->admin->id,
    ]);

    $f->approve($f->principal, $request);

    $day = StaffAttendanceDay::query()->where('staff_id', $f->karmaStaff->id)->sole();
    expect([$day->status, $day->source, $day->checked_in_at, $day->marked_by_user_id])
        ->toBe([StaffDayStatus::Leave, StaffDaySource::LeaveApproval, null, $f->principal->id]);
});

it('checks the shape of every asked field before any rule', function (string $field, mixed $value): void {
    $f = LeaveAsks::school();

    expect(fn () => $f->ask($f->karma, [$field => $value]))
        ->toThrow(fn (ValidationException $e) => expect(array_keys($e->errors()))->toBe([$field]))
        ->and(LeaveRequest::query()->count())->toBe(0);
})->with([
    'an id that is no uuid' => ['id', 'not-a-uuid'],
    'an id that is a version 4 uuid' => ['id', '9b2e8f10-3c4d-4e5f-8a6b-7c8d9e0f1a2b'],
    'no leave type' => ['leave_type_id', null],
    'a leave type that is no uuid' => ['leave_type_id', 'casual'],
    'no first day' => ['from_date', null],
    'a first day in another format' => ['from_date', '15/03/2027'],
    'no last day' => ['to_date', null],
    'a last day in another format' => ['to_date', '2027-3-17'],
]);

it('refuses a request with no leave type, first day or last day given at all', function (string $field): void {
    $f = LeaveAsks::school();
    $input = ['leave_type_id' => LeaveLedgers::type(LeaveSystemKey::Casual)->id, 'from_date' => '2027-03-15', 'to_date' => '2027-03-17', 'reason' => 'A family wedding'];
    unset($input[$field]);

    expect(fn () => app(AskLeave::class)->handle($input))
        ->toThrow(fn (ValidationException $e) => expect(array_keys($e->errors()))->toBe([$field]));
})->with(['leave_type_id', 'from_date', 'to_date']);

it('reads a ledger line\'s year as a number even before it is stored', function (): void {
    $line = new LeaveLedgerLine;
    $line->setAttribute('leave_year', '2027');

    expect($line->leave_year)->toBe(2027);
});

it('takes an id of null as none, and stores an id given in capitals as the lowercase id it answers again', function (): void {
    $f = LeaveAsks::school();
    expect($f->ask($f->karma, ['id' => null])->status)->toBe(LeaveRequestStatus::Waiting);

    $id = (string) Str::uuid7();
    $first = $f->ask($f->karma, ['id' => strtoupper($id), 'from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    $again = $f->ask($f->karma, ['id' => strtoupper($id), 'from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    expect($first->id)->toBe($id)
        ->and($again->id)->toBe($id)
        ->and(LeaveRequest::query()->count())->toBe(2);
});

it('says "after your waiting requests" when a single day waits', function (): void {
    $f = LeaveAsks::school();
    $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15']);

    expect(LeaveAsks::refusal(fn () => $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-04-02'])))
        ->toBe([409, 'leave.request.over_balance', 'This is 10 days, but you have 9 days of casual leave left after your waiting requests.']);
});

it('names the next daily run by its 00:30 UTC time: today before it, tomorrow from it', function (string $now, string $opens): void {
    $f = LeaveAsks::school();
    ActsInSchool::signedIn($f->school, $f->admin);
    $study = app(SaveLeaveType::class)->handle(null, ['name' => 'Study leave', 'is_paid' => false, 'counting' => 'school_days', 'yearly_days' => '5', 'carries_forward' => false, 'effective_year' => 2027]);
    Carbon::setTestNow($now);

    expect(LeaveAsks::refusal(fn () => $f->ask($f->karma, ['type' => $study->id, 'from_date' => '2027-03-22', 'to_date' => '2027-03-22'])))
        ->toBe([409, 'leave.request.year_not_open', "Leave for 2027 opens on {$opens} Mar 2027. Ask again from then."]);
})->with([
    'half a minute before the run' => ['2027-03-11 00:29:30', '11'],
    'half a minute after it' => ['2027-03-11 00:30:30', '12'],
    'a quarter of an hour after it' => ['2027-03-11 00:45:00', '12'],
]);

it('keeps the staff lock through a savepoint that locks again and rolls back, or rolls back without locking', function (): void {
    $f = LeaveAsks::school();
    ActsInSchool::signedIn($f->school, $f->admin);
    $writer = app(LeaveLedgerWriter::class);
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    $inner = function (bool $lock) use ($writer, $f): void {
        try {
            Transactions::run(function () use ($writer, $f, $lock): void {
                if ($lock) {
                    $writer->lock($f->karmaStaff->id);
                }
                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }
    };

    Transactions::run(function () use ($writer, $f, $casual, $inner): void {
        $writer->lock($f->karmaStaff->id);
        $inner(true);
        $inner(false);
        // Another connection's transaction ending says nothing of this one's locks.
        DB::connection('pgsql_owner')->beginTransaction();
        DB::connection('pgsql_owner')->rollBack();

        $writer->adjust($f->karmaStaff->id, $casual, 2027, 1.0, 'Still locked');
    });

    expect(LeaveLedgerLine::query()->where('note', 'Still locked')->sole()->recorded_by_user_id)->toBe($f->admin->id);
});

it('records nobody on a line written with nobody signed in, and refuses 0 or fewer days', function (): void {
    $f = LeaveAsks::school();
    $writer = app(LeaveLedgerWriter::class);
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    app()->forgetInstance(AccessContext::class);
    Auth::forgetGuards();

    $line = Transactions::run(function () use ($writer, $f, $casual): LeaveLedgerLine {
        $writer->lock($f->karmaStaff->id);

        return $writer->adjust($f->karmaStaff->id, $casual, 2027, 1.0, 'By the system');
    });
    expect($line->recorded_by_user_id)->toBeNull();

    $opening = LeaveYearOpening::query()->where('staff_id', $f->karmaStaff->id)->firstOrFail();
    foreach ([0.0, -0.5] as $days) {
        expect(fn () => $writer->grant($opening, $days))->toThrow(InvalidArgumentException::class, "Days must be more than 0, not [{$days}].");
    }
});

it('writes a grant, carry and lapse of exactly one day', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);
    $save = fn (string $name, bool $carries) => app(SaveLeaveType::class)->handle(null, ['name' => $name, 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => '1', 'carries_forward' => $carries, 'carry_forward_cap' => null, 'effective_year' => 2027]);
    $carry = $save('Short carried leave', true);
    $lapse = $save('Short lapsing leave', false);
    LeaveLedgers::grantNow();
    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();

    $lines = fn (LeaveType $type): array => LeaveLedgerLine::query()->where('staff_id', $f->karmaStaff->id)->where('leave_type_id', $type->id)
        ->orderBy('leave_year')->orderBy('days')->get()->map(fn (LeaveLedgerLine $l): array => [$l->leave_year, $l->kind, $l->days])->all();
    expect($lines($carry))->toBe([[2027, LedgerKind::CarryForward, -1.0], [2027, LedgerKind::Grant, 1.0], [2028, LedgerKind::CarryForward, 1.0], [2028, LedgerKind::Grant, 1.0]])
        ->and($lines($lapse))->toBe([[2027, LedgerKind::Lapse, -1.0], [2027, LedgerKind::Grant, 1.0], [2028, LedgerKind::Grant, 1.0]]);
});

it('reads a ledger line back with its year as a number and its time as an immutable date', function (): void {
    $f = LeaveAsks::school();
    $line = LeaveLedgerLine::query()->where('staff_id', $f->karmaStaff->id)->firstOrFail();

    expect($line->leave_year)->toBe(2027)
        ->and($line->created_at)->toBeInstanceOf(CarbonImmutable::class);
});

it('lists a request for a decider\'s own staff record submitted by someone else nowhere for them, and everything to a decider with no staff record', function (): void {
    $f = LeaveAsks::school();
    $karmas = $f->ask($f->karma);
    ActsInSchool::signedIn($f->school, $f->admin);
    $forPema = LeaveLedgers::waiting($f->principalStaff, LeaveSystemKey::Earned, '2027-04-05', '2027-04-05', 1, 2027);
    $ids = fn (AccessContext $access): array => LeaveApprovalsQuery::waiting($access)->pluck('id')->all();

    $pema = new AccessContext($f->principal->id, [Role::Principal], $f->principalStaff->id, [], null, app(PermissionRegistry::class));
    $nobody = new AccessContext($f->principal->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class));
    expect($ids($pema))->toBe([$karmas->id])
        ->and($ids($nobody))->toBe([$karmas->id, $forPema->id]);
});

it('never shows a part of a balance as -0', function (): void {
    $f = LeaveAsks::school();
    leaveNobody();
    Sanctum::actingAs($f->karma);

    $content = (string) http()->getJson("/api/v1/schools/{$f->school->id}/leave/balances")->assertOk()->getContent();
    expect($content)->toContain('"taken":0,')->toContain('"lapsed":0,')
        ->and(str_contains($content, ':-0'))->toBeFalse();
});

it('reads who else is away in three queries, by first day, then name, then request', function (): void {
    $f = LeaveAsks::school();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    $person = fn (string $name): Staff => Staff::factory()->create(['name' => $name]);
    $away = fn (Staff $staff, string $from, ?string $id = null): LeaveRequest => LeaveRequest::factory()->create([
        'staff_id' => $staff->id, 'leave_type_id' => $casual->id, 'from_date' => $from, 'to_date' => '2027-03-19', 'days' => 1, 'leave_year' => 2027,
        ...($id === null ? [] : ['id' => $id]),
    ]);
    // Made in an order that is none of the sorted ones: Pema's request before Deki's, the later Tashi's first.
    [$low, $high] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $away($person('Tashi Dorji'), '2027-03-17', $high);
    $away($person('Ap Dorji'), '2027-03-16');
    $away($f->principalStaff, '2027-03-15');
    $away($f->adminStaff, '2027-03-15');
    $away($person('Tashi Dorji'), '2027-03-17', $low);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $during = app(LeaveOverlaps::class)->during(CarbonImmutable::parse('2027-03-15'), CarbonImmutable::parse('2027-03-19'), $f->karmaStaff->id);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBe(3)
        ->and(array_map(fn (array $row): array => [$row['from_date'], $row['name'], $row['type'], $row['status']], $during))->toBe([
            ['2027-03-15', 'Deki Wangmo', 'Casual leave', 'waiting'],
            ['2027-03-15', 'Pema Choden', 'Casual leave', 'waiting'],
            ['2027-03-16', 'Ap Dorji', 'Casual leave', 'waiting'],
            ['2027-03-17', 'Tashi Dorji', 'Casual leave', 'waiting'],
            ['2027-03-17', 'Tashi Dorji', 'Casual leave', 'waiting'],
        ])
        ->and(LeaveRequest::query()->whereIn('staff_id', array_column(array_slice($during, 3), 'staff_id'))->orderBy('id')->pluck('id')->all())->toBe([$low, $high])
        ->and(array_column(array_slice($during, 3), 'staff_id'))->toBe(LeaveRequest::query()->whereKey([$low, $high])->orderBy('id')->pluck('staff_id')->all());
});

it('offers the current leave year and every year opened, newest first, for everyone or one person', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(StartingLeaveTypes::class)->seedIfNone();
    $policies = app(LeavePolicies::class);
    expect($policies->shownYears())->toBe([2027]);

    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    $version = $policies->for($casual, 2027);
    $open = fn (Staff $staff, int $year) => LeaveYearOpening::factory()->create(['staff_id' => $staff->id, 'leave_type_id' => $casual->id, 'leave_year' => $year, 'policy_version_id' => $version?->id]);
    $open($f->karmaStaff, 2025);
    $open($f->karmaStaff, 2027);
    $open($f->principalStaff, 2026);
    $open($f->karmaStaff, 2023);

    expect($policies->shownYears())->toBe([2027, 2026, 2025, 2023])
        ->and($policies->shownYears($f->principalStaff->id))->toBe([2027, 2026])
        ->and($policies->shownYears($f->karmaStaff->id))->toBe([2027, 2025, 2023]);
});

it('holds or locks the leave year start only inside a transaction', function (): void {
    $f = LeaveAsks::school(grant: false);
    $policies = app(LeavePolicies::class);

    expect(fn () => $policies->holdStartMonth())->toThrow(NotInTransaction::class, 'LeavePolicies::holdStartMonth()')
        ->and(fn () => $policies->lockStartMonth())->toThrow(NotInTransaction::class, 'LeavePolicies::lockStartMonth()')
        ->and(Transactions::run(fn (): int => $policies->lockStartMonth()))->toBe(1);
});

it('answers decided() for a limit of at least one only', function (): void {
    $f = LeaveAsks::school();
    $f->reject($f->principal, $f->ask($f->karma));
    $f->reject($f->principal, $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']));
    ActsInSchool::signedIn($f->school, $f->admin);
    $approvals = app(LeaveApprovals::class);

    expect($approvals->decided(1))->toHaveCount(1)
        ->and($approvals->decided(0))->toBe([])
        ->and($approvals->decided(-1))->toBe([]);
    leaveNobody();
    expect(app(LeaveApprovals::class)->decided(5))->toBe([]);
});

it('finds a request with its staff member, type and decider loaded, never lazily', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);
    $f->reject($f->principal, $request);
    ActsInSchool::signedIn($f->school, $f->admin);
    Model::preventLazyLoading();

    $view = app(LeaveApprovals::class)->find($request->id);
    expect([$view?->staffName, $view?->leaveTypeName, $view?->decidedByName])->toBe(['Karma Dorji', 'Casual leave', 'Pema Choden']);
});

it('names each other person away once, asked when it was submitted, and counts carried and adjusted days as entitled', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-19']);
    // Deki asks twice in the span; Sonam once after.
    $f->ask($f->admin, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15']);
    $f->ask($f->admin, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16']);
    ActsInSchool::none();
    $sonam = ActsInSchool::userWithRole($f->school, Role::Facilitator, 'sonam@example.com');
    ChildLeaves::named($f->school, ActsInSchool::staffOf($f->school, 'sonam@example.com'), 'Sonam Dema');
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::grantNow();
    $f->ask($sonam, ['from_date' => '2027-03-17', 'to_date' => '2027-03-17']);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(AdjustLeaveBalance::class)->handle($f->karmaStaff, LeaveLedgers::type(LeaveSystemKey::Casual), 2.0, 'Opening balance');
    LeaveLedgerLine::factory()->create(['staff_id' => $f->karmaStaff->id, 'leave_type_id' => LeaveLedgers::type(LeaveSystemKey::Casual)->id, 'kind' => LedgerKind::CarryForward, 'days' => 3, 'note' => null,
        'opening_id' => LeaveYearOpening::query()->where('staff_id', $f->karmaStaff->id)->where('leave_type_id', LeaveLedgers::type(LeaveSystemKey::Casual)->id)->where('leave_year', 2027)->value('id')]);
    $request->forceFill(['submitted_at' => '2027-03-01 03:00:00'])->save();

    ActsInSchool::signedIn($f->school, $f->principal);
    $view = app(LeaveApprovals::class)->find($request->id);
    expect($view?->alsoOnLeave)->toBe(['Deki Wangmo', 'Sonam Dema'])
        ->and($view?->askedAt->toIso8601ZuluString())->toBe('2027-03-01T03:00:00Z')
        ->and($view?->entitled)->toBe('15');
});

it('reads a request with no submitted time as asked when it was made', function (): void {
    $f = LeaveAsks::school();
    ActsInSchool::signedIn($f->school, $f->admin);
    $request = LeaveRequest::factory()->create(['staff_id' => $f->karmaStaff->id, 'leave_type_id' => LeaveLedgers::type(LeaveSystemKey::Casual)->id, 'from_date' => '2027-03-22', 'to_date' => '2027-03-22', 'days' => 1, 'leave_year' => 2027]);
    expect($request->refresh()->submitted_at)->toBeNull();

    expect(app(LeaveApprovals::class)->find($request->id)?->askedAt->toIso8601ZuluString())->toBe('2027-03-10T04:00:00Z');
});

it('loads a request\'s staff member, type and decider itself when it was read with others', function (): void {
    $f = LeaveAsks::school();
    $f->ask($f->karma);
    $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    ActsInSchool::signedIn($f->school, $f->admin);
    // Read as part of a list, so a lazy load of any of them would be refused.
    Model::preventLazyLoading();
    $requests = LeaveRequest::query()->orderBy('from_date')->get();

    expect(app(LeaveApprovalsService::class)->view($requests->firstOrFail())->staffName)->toBe('Karma Dorji');
});

it('shows no "-0", and names each year select option by its year', function (): void {
    expect(LeaveDays::number(-0.0))->toBe('0')
        ->and(LeaveDays::number(-1.5))->toBe('-1.5')
        ->and(LeaveYear::options([2027, 2026], 1))->toBe([2027 => '2027 (1 Jan 2027 to 31 Dec 2027)', 2026 => '2026 (1 Jan 2026 to 31 Dec 2026)']);
});

it('seeds the starting types in positions 1 to 5, once, and does not try again', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);

    expect(app(StartingLeaveTypes::class)->seedIfNone())->toBeTrue();
    $tried = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$tried): void {
        $tried += str_starts_with($sql, 'insert') ? 1 : 0;
    });
    expect(app(StartingLeaveTypes::class)->seedIfNone())->toBeFalse()
        ->and($tried)->toBe(0)
        ->and(LeaveType::query()->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4, 5]);
});

it('places a new type after the last, and the first of a school at 1', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);
    $save = fn (string $name) => app(SaveLeaveType::class)->handle(null, ['name' => $name, 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => '5', 'carries_forward' => false, 'effective_year' => 2027]);

    $study = $save('Study leave');
    expect($study->position)->toBe(1)
        ->and($save('Training leave')->position)->toBe(2);
    $study->forceFill(['position' => 9])->save();
    expect($save('Sports leave')->position)->toBe(10);
});

it('reads a policy\'s numbers and year exactly as typed, with spaces, and refuses the rest', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);
    $save = fn (string $name, mixed $year = 2027, mixed $days = '5', mixed $cap = null) => app(SaveLeaveType::class)->handle(null, [
        'name' => $name, 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => $days, 'carries_forward' => true, 'carry_forward_cap' => $cap, 'effective_year' => $year,
    ]);

    // A cap of spaces is no cap; a year with spaces around it is that year.
    $type = $save('Study leave', year: ' 2027 ', cap: '   ');
    $version = app(LeavePolicies::class)->for($type, 2027);
    expect([$version?->effective_year, $version?->yearly_days, $version?->carry_forward_cap])->toBe([2027, 5.0, null]);

    foreach ([2027.0, null] as $year) {
        expect(refusedWith(fn () => $save('Other leave', year: $year)))->toBe('effective_year|leave.policy.year_invalid');
    }
    foreach ([-1, 367, 10.25, '-1'] as $days) {
        expect(refusedWith(fn () => $save('Other leave', days: $days)))->toBe('yearly_days|leave.policy.days_invalid');
    }
    expect($save('Long leave', days: 366)->name)->toBe('Long leave');
});

it('changes nothing, and refuses nothing, when an opened year\'s policy is saved as it is with whole numbers', function (): void {
    $f = LeaveAsks::school();
    ActsInSchool::signedIn($f->school, $f->admin);
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);

    $saved = app(SaveLeaveType::class)->handle($casual, ['name' => 'Casual leave', 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => 10, 'carries_forward' => false, 'carry_forward_cap' => null, 'effective_year' => 2027]);
    expect($saved->id)->toBe($casual->id)
        ->and(app(LeavePolicies::class)->for($casual, 2027)?->yearly_days)->toBe(10.0);
});

it('opens the types after one with no policy for the year', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(StartingLeaveTypes::class)->seedIfNone();
    $save = fn (string $name, int $year) => app(SaveLeaveType::class)->handle(null, ['name' => $name, 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => '4', 'carries_forward' => false, 'effective_year' => $year]);
    // Made in this order, so read in this order: one that starts next year, then one for this year.
    $save('Study leave', 2028);
    $training = $save('Training leave', 2027);

    LeaveLedgers::grantNow();

    expect(LeaveLedgers::balance($f->karmaStaff, $training, 2027)->granted)->toBe(4.0);
});

it('names one decider by each school\'s own staff record, and looks each one up once a school (DeciderNames)', function (): void {
    [$east, $west] = twoSchools();
    $email = 'sonam.decides@example.com';
    $sonam = ActsInSchool::userWithRole($east, Role::Principal, $email);
    expect(ActsInSchool::userWithRole($west, Role::Principal, $email)->id)->toBe($sonam->id);
    inSchool($east, fn () => Staff::query()->where('email', $email)->update(['name' => 'Sonam Choden']));
    inSchool($west, fn () => Staff::query()->where('email', $email)->update(['name' => 'Sonam C. Wangmo']));
    $names = app(DeciderNames::class);

    // One user, two schools, two staff records: each school reads its own name, in either order, from one instance.
    expect(inSchool($east, fn () => $names->staffName($sonam)))->toBe('Sonam Choden')
        ->and(inSchool($west, fn () => $names->staffName($sonam)))->toBe('Sonam C. Wangmo')
        ->and(inSchool($east, fn () => $names->staffName($sonam)))->toBe('Sonam Choden');

    // Asked again in a school it has read, it asks the database nothing.
    $queries = inSchool($west, function () use ($names, $sonam): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect($names->staffName($sonam))->toBe('Sonam C. Wangmo');

        return DB::getQueryLog();
    });
    expect($queries)->toBe([]);
});
