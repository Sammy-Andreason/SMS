<?php

declare(strict_types=1);

use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Overview\Models\RollCallReminder;
use App\Modules\People\Models\Staff;
use App\Modules\People\Support\Audiences as PeopleAudiences;
use App\Modules\School\Models\Section;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Recipient;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceReporting as R;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves;
use Tests\Support\OverviewApi as O;

/*
 * "Remind" on the principal's today (G1, P29): each roll-call taker of a section with no roll call yet is told once a
 * day, never the caller; a closed day and a day with no one left to remind are refused.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * O::school() with a third section V C with no class facilitator, so the principal takes it.
 *
 * @return array{school: School, a: Section, b: Section, c: Section, karma: User, pema: User, deki: User, karmaStaff: Staff, pemaStaff: Staff, dekiStaff: Staff}
 */
function ovrSchool(): array
{
    $f = O::school();

    return [...$f, 'c' => O::section($f['school'], $f['a'], 'C', null)];
}

/** @return list<array{string, string}> the reminder rows of $school, as [date, section id], in order */
function ovrRows(School $school): array
{
    return inSchool($school, fn (): array => array_values(RollCallReminder::query()->orderBy('reminder_date')->orderBy('reminded_at')->orderBy('section_id')->get()
        ->map(fn (RollCallReminder $r): array => [$r->reminder_date->toDateString(), $r->section_id])->all()));
}

it('reminds each taker once for their missing sections, never the caller', function (): void {
    $f = ovrSchool();
    // Pema also takes V D's roll call: one notice for both her sections.
    $d = O::section($f['school'], $f['a'], 'D', $f['pemaStaff']);

    $json = O::remind($f['school'], $f['deki'])->assertOk()->json();

    // V C is the principal's own: never reminded.
    expect($json)->toBe(['sections' => [$f['a']->id, $f['b']->id, $d->id], 'takers' => 2])
        ->and(O::notices($f['school']))->toBe([
            [$f['karmaStaff']->id, 'Roll call not taken yet', 'V · A has no roll call for Wed 6 May. Please take it now. Reminder from Deki Yangzom.', 'attendance.roll_call', $f['a']->id],
            [$f['pemaStaff']->id, 'Roll call not taken yet', 'V · B, V · D has no roll call for Wed 6 May. Please take it now. Reminder from Deki Yangzom.', 'attendance.roll_call', $f['b']->id],
        ])
        ->and(ovrRows($f['school']))->toBe([[S::TODAY, $f['a']->id], [S::TODAY, $f['b']->id], [S::TODAY, $d->id]]);

    $row = inSchool($f['school'], fn (): RollCallReminder => RollCallReminder::query()->where('section_id', $f['b']->id)->sole());
    expect($row->taker_staff_id)->toBe($f['pemaStaff']->id)
        ->and($row->reminded_by_user_id)->toBe($f['deki']->id)
        ->and($row->reminded_at->toIso8601String())->toBe('2026-05-06T04:00:00+00:00');
});

it('reminds a section once a day and opens again when another section goes missing', function (): void {
    $f = ovrSchool();
    // V A's roll call is taken; V B is reminded.
    R::rollCalls($f['school'], $f['karma'], $f['a'], [S::TODAY]);
    expect(O::remind($f['school'], $f['deki'])->assertOk()->json())->toBe(['sections' => [$f['b']->id], 'takers' => 1]);
    O::remind($f['school'], $f['deki'])->assertStatus(409)->assertJsonPath('code', 'overview.nothing_to_remind');

    // A new section of Karma's appears with no roll call: remind opens again for it alone.
    $e = O::section($f['school'], $f['a'], 'E', $f['karmaStaff']);
    expect(O::today($f['school'], $f['deki'])->json('can_remind'))->toBeTrue()
        ->and(O::remind($f['school'], $f['deki'])->assertOk()->json())->toBe(['sections' => [$e->id], 'takers' => 1]);

    // The next morning every section is missing again, and each is reminded again.
    Carbon::setTestNow('2026-05-07 03:00:00');
    expect(O::remind($f['school'], $f['deki'])->assertOk()->json())->toBe(['sections' => [$f['a']->id, $f['b']->id, $e->id], 'takers' => 2])
        ->and(O::notices($f['school']))->toHaveCount(4);
});

it('refuses on a closed day and when nothing is left to remind', function (): void {
    $f = ovrSchool();
    ChildLeaves::holiday($f['school'], S::TODAY);
    O::remind($f['school'], $f['deki'])->assertStatus(409)
        ->assertJsonPath('code', 'overview.not_a_school_day')
        ->assertJsonPath('detail', 'This is not a school day.');

    // Thursday: every roll call but the principal's own V C is taken, so nobody is left to remind.
    Carbon::setTestNow('2026-05-07 04:00:00');
    R::rollCalls($f['school'], $f['karma'], $f['a'], ['2026-05-07']);
    R::rollCalls($f['school'], $f['pema'], $f['b'], ['2026-05-07']);
    O::remind($f['school'], $f['deki'])->assertStatus(409)->assertJsonPath('code', 'overview.nothing_to_remind');

    // A facilitator may not remind.
    O::remind($f['school'], $f['karma'])->assertForbidden();
    expect(O::notices($f['school']))->toBe([])
        ->and(ovrRows($f['school']))->toBe([]);
});

it('reminds once when tapped twice', function (): void {
    $f = ovrSchool();
    $key = (string) Str::uuid7();

    $first = O::remind($f['school'], $f['deki'], $key)->assertOk()->json();
    // The same tap sent again (the same key) answers the same; a second tap is told there is no one left.
    $again = O::remind($f['school'], $f['deki'], $key)->assertOk()->json();
    O::remind($f['school'], $f['deki'])->assertStatus(409)->assertJsonPath('code', 'overview.nothing_to_remind');

    expect($again)->toBe($first)
        ->and(O::notices($f['school']))->toHaveCount(2)
        ->and(ovrRows($f['school']))->toHaveCount(2);
});

it('puts no section or name in the push', function (): void {
    $f = ovrSchool();
    inSchool($f['school'], fn () => DeviceToken::factory()->create(['user_id' => $f['karma']->id]));

    O::remind($f['school'], $f['deki'])->assertOk();

    $sent = fakePush()->sent();
    expect($sent)->toHaveCount(1);
    $message = $sent[0]['message'];
    expect(array_keys($message->data()))->toBe(['type', 'school_id', 'record_id'])
        ->and($message->data()['type'])->toBe('overview.roll_call_reminder')
        ->and($message->data()['record_id'])->toBe($f['a']->id)
        ->and($message->notification())->toBe(['title' => 'New notice', 'body' => 'Open the app to read it.']);
    $all = json_encode([$message->data(), $message->notification()], JSON_THROW_ON_ERROR);
    expect($all)->not->toContain('V · A')
        ->and($all)->not->toContain('Deki')
        ->and($all)->not->toContain('Karma');
});

it('counts only the takers told: one archived since the list was read has a row but no notice (Phase G review M5)', function (): void {
    $f = ovrSchool();
    // Karma, the first taker, is archived between the list and the notice: People's audience no longer finds him (as
    // Audiences::staff answers for an archived staff member). Faked, as the list already leaves archived takers out.
    // Pema, after him, is still told.
    $goneId = $f['karmaStaff']->id;
    app()->bind(Audiences::class, fn (): Audiences => new readonly class(app(PeopleAudiences::class), $goneId) implements Audiences
    {
        public function __construct(private Audiences $people, private string $gone) {}

        public function familyOf(string $studentId): array
        {
            return $this->people->familyOf($studentId);
        }

        public function staff(string $staffId): ?Recipient
        {
            return $staffId === $this->gone ? null : $this->people->staff($staffId);
        }

        public function principals(): array
        {
            return $this->people->principals();
        }
    });

    // Both sections are reminded (their rows stand, so they are not reminded again today); only Pema was told.
    expect(O::remind($f['school'], $f['deki'])->assertOk()->json())->toBe(['sections' => [$f['a']->id, $f['b']->id], 'takers' => 1])
        ->and(array_column(O::notices($f['school']), 0))->toBe([$f['pemaStaff']->id])
        ->and(ovrRows($f['school']))->toBe([[S::TODAY, $f['a']->id], [S::TODAY, $f['b']->id]]);
});

it('reminds whoever stands in for a taker on approved leave, never the one away (Phase G review M4)', function (): void {
    $f = ovrSchool();
    // Karma's full-day leave today, approved by Deki: the principal takes V A's roll call today.
    inSchool($f['school'], function () use ($f): void {
        $leave = LeaveRequest::factory()->create(['staff_id' => $f['karmaStaff']->id, 'from_date' => S::TODAY, 'to_date' => S::TODAY, 'days' => 1, 'leave_year' => 2026, 'submitted_by_user_id' => $f['karma']->id]);
        $leave->forceFill(['status' => LeaveRequestStatus::Approved, 'decision' => ApprovalDecision::Approved, 'decided_at' => now(), 'decided_by_user_id' => $f['deki']->id])->save();
    });
    // Someone other than the principal may remind (a custom role), so the stand-in is not the caller.
    $sonam = O::customRole($f['school'], 'sonam@example.com', 'Sonam Tobgay', ['overview.roll_call.remind']);

    expect(O::remind($f['school'], $sonam)->assertOk()->json())->toBe(['sections' => [$f['a']->id, $f['b']->id, $f['c']->id], 'takers' => 2])
        // Deki for V A (standing in) and her own V C; Pema for V B; Karma, away, is not told.
        ->and(array_map(fn (array $n): array => [$n[0], $n[2]], O::notices($f['school'])))->toEqualCanonicalizing([
            [$f['dekiStaff']->id, 'V · A, V · C has no roll call for Wed 6 May. Please take it now. Reminder from Sonam Tobgay.'],
            [$f['pemaStaff']->id, 'V · B has no roll call for Wed 6 May. Please take it now. Reminder from Sonam Tobgay.'],
        ])
        ->and(inSchool($f['school'], fn (): string => RollCallReminder::query()->where('section_id', $f['a']->id)->sole()->taker_staff_id))->toBe($f['dekiStaff']->id);

    // The principal, the stand-in, asking herself is told there is no one left.
    O::remind($f['school'], $f['deki'])->assertStatus(409)->assertJsonPath('code', 'overview.nothing_to_remind');
});

it('reminds the stand-in too when the taker reminded earlier goes on leave that day (owner decision D51)', function (): void {
    $f = ovrSchool();
    $sonam = O::customRole($f['school'], 'sonam@example.com', 'Sonam Tobgay', ['overview.roll_call.remind', 'overview.today.view']);
    // 10:00: Karma is reminded for V A, Pema for V B, Deki for V C.
    expect(O::remind($f['school'], $sonam)->assertOk()->json('takers'))->toBe(3);

    // Then Karma's leave for today is approved: Deki stands in for V A.
    inSchool($f['school'], function () use ($f): void {
        $leave = LeaveRequest::factory()->create(['staff_id' => $f['karmaStaff']->id, 'from_date' => S::TODAY, 'to_date' => S::TODAY, 'days' => 1, 'leave_year' => 2026, 'submitted_by_user_id' => $f['karma']->id]);
        $leave->forceFill(['status' => LeaveRequestStatus::Approved, 'decision' => ApprovalDecision::Approved, 'decided_at' => now(), 'decided_by_user_id' => $f['deki']->id])->save();
    });

    // V A counts as reminded for Karma, not for Deki: today shows no reminder beside her name, and she can be reminded.
    $today = O::today($f['school'], $sonam)->assertOk();
    expect($today->json('roll_call.0.taker_staff_id'))->toBe($f['dekiStaff']->id)
        ->and($today->json('roll_call.0.reminded_at'))->toBeNull()
        ->and($today->json('roll_call.1.reminded_at'))->not->toBeNull()
        ->and($today->json('can_remind'))->toBeTrue();

    expect(O::remind($f['school'], $sonam)->assertOk()->json())->toBe(['sections' => [$f['a']->id], 'takers' => 1])
        ->and(array_map(fn (array $n): array => [$n[0], $n[2]], array_slice(O::notices($f['school']), 3)))->toBe([
            [$f['dekiStaff']->id, 'V · A has no roll call for Wed 6 May. Please take it now. Reminder from Sonam Tobgay.'],
        ])
        ->and(inSchool($f['school'], fn (): array => RollCallReminder::query()->where('section_id', $f['a']->id)->orderBy('taker_staff_id')->pluck('taker_staff_id')->all()))
        ->toEqualCanonicalizing([$f['karmaStaff']->id, $f['dekiStaff']->id])
        ->and(O::today($f['school'], $sonam)->json('roll_call.0.reminded_at'))->not->toBeNull()
        ->and(O::today($f['school'], $sonam)->json('can_remind'))->toBeFalse();

    // Each taker once a day: nothing is left to remind.
    O::remind($f['school'], $sonam)->assertStatus(409)->assertJsonPath('code', 'overview.nothing_to_remind');
});
