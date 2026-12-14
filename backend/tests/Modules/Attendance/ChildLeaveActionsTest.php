<?php

declare(strict_types=1);

use App\Modules\Attendance\Actions\AnswerChildLeave;
use App\Modules\Attendance\Actions\AskChildLeave;
use App\Modules\Attendance\Actions\RebuildMonthlySummaries;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Http\Problem;
use App\Platform\Identity\Models\User;
use App\Platform\Sync\SyncCounter;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves as L;

/*
 * The leave Actions and the counter lock of the attendance Actions, called as the controllers call them (the
 * controllers check the same fields first, so the Actions' own rules are reached only by calling them directly).
 */

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * AskChildLeave as the parent $user of $enrolment's student, signed in at $school.
 *
 * @param  array<array-key, mixed>  $input
 */
function askAs(School $school, User $user, Enrolment $enrolment, array $input): ChildLeaveRequest
{
    Auth::forgetGuards();
    Auth::shouldUse('web');
    ActsInSchool::signedIn($school, $user);
    try {
        return app(AskChildLeave::class)->handle(Student::query()->findOrFail($enrolment->student_id), $input);
    } finally {
        ActsInSchool::none();
    }
}

/** AnswerChildLeave as $user, signed in at $school; $access, when given, is the access to answer with. */
function answerAs(School $school, User $user, string $requestId, bool $accept, ?string $note, ?Closure $access = null): void
{
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $signedIn = ActsInSchool::signedIn($school, $user);
    if ($access !== null) {
        app()->instance(AccessContext::class, $access($signedIn));
    }
    try {
        app(AnswerChildLeave::class)->handle(ChildLeaveRequest::query()->findOrFail($requestId), $accept, $note);
    } finally {
        ActsInSchool::none();
    }
}

it('refuses what the leave rules refuse, field by field', function (string $label, array $change): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $input = array_merge(L::body(S::TODAY, S::TODAY), $change);
    $input = array_filter($input, fn (mixed $value): bool => $value !== '__missing__');

    expect(fn () => askAs($f['school'], $parent, $f['choki'], $input))->toThrow(ValidationException::class);
})->with([
    'no first day' => ['no first day', ['first_day' => '__missing__']],
    'first day with a time' => ['first day with a time', ['first_day' => '2026-05-06 10:00', 'last_day' => '2026-05-07']],
    'no last day' => ['no last day', ['last_day' => '__missing__']],
    'last day with a time' => ['last day with a time', ['last_day' => '2026-05-06 10:00']],
    'last day before the first' => ['last day before the first', ['first_day' => '2026-05-07', 'last_day' => '2026-05-06']],
    'no reason' => ['no reason', ['reason' => '__missing__']],
    'a reason not in the list' => ['a reason not in the list', ['reason' => 'party']],
    'a note that is a number' => ['a note that is a number', ['note' => 7]],
    'a note over 500 characters' => ['a note over 500 characters', ['note' => str_repeat('a', 501)]],
    'an id that is not a version 7 uuid' => ['an id that is not a version 7 uuid', ['id' => '9b2f4c3e-7a41-4d2b-8c1e-5f6a7b8c9d0e']],
]);

it('takes a null id and a missing note, and keeps the id in lower case', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    [, $tashiParent] = L::parentOf($f['school'], $f['tashi'], 'Ugyen Dorji', 'ugyen@example.com');

    $plain = askAs($f['school'], $parent, $f['choki'], ['id' => null, 'first_day' => S::TODAY, 'last_day' => S::TODAY, 'reason' => 'sick']);
    $id = S::id();
    $named = askAs($f['school'], $tashiParent, $f['tashi'], L::body(S::TODAY, S::TODAY, id: strtoupper($id)));

    expect($plain->wasRecentlyCreated)->toBeTrue()
        ->and($plain->note)->toBeNull()
        ->and($named->id)->toBe($id);
});

it('trims the note of a leave ask, and a note of spaces is no note for "other"', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);

    $request = askAs($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY, note: '  Fever since last night  '));
    $refusal = null;
    try {
        askAs($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07', 'other', '   '));
    } catch (Problem $problem) {
        $refusal = $problem->problemCode;
    }

    expect($request->note)->toBe('Fever since last night')
        ->and($refusal)->toBe('child_leave.note_required');
});

it('locks the child before it looks for a clash', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);

    $locks = lockingSelects(fn () => askAs($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY)));

    expect(array_values(array_filter($locks, fn (string $sql): bool => str_contains($sql, 'from "students"'))))->toHaveCount(1);
});

it('answers 403 child_leave.not_yours_to_answer to an answerer with no staff record', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));
    $staffless = fn (AccessContext $access): AccessContext => new AccessContext($access->userId, $access->roles, null, [], null, app(PermissionRegistry::class));

    try {
        answerAs($f['school'], $f['deki'], $id, true, null, $staffless);
        $refusal = null;
    } catch (Problem $problem) {
        $refusal = $problem->getStatusCode().' '.$problem->problemCode;
    }

    expect($refusal)->toBe('403 child_leave.not_yours_to_answer');
});

it('trims the answer note, and a note of spaces is no note', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    [, $tashiParent] = L::parentOf($f['school'], $f['tashi'], 'Ugyen Dorji', 'ugyen@example.com');
    $choki = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));
    $tashi = L::asked($f['school'], $tashiParent, $f['tashi'], L::body(S::TODAY, S::TODAY));

    answerAs($f['school'], $f['karma'], $choki, true, '  Back on Monday  ');
    answerAs($f['school'], $f['karma'], $tashi, false, '   ');

    expect(L::stored($f['school'], $choki)->answer_note)->toBe('Back on Monday')
        ->and(L::stored($f['school'], $tashi)->answer_note)->toBeNull();
});

it('takes the attendance counter lock first when it rebuilds monthly summaries', function (): void {
    $f = S::school();

    $some = lockingSelects(fn () => inSchool($f['school'], fn () => app(RebuildMonthlySummaries::class)->forKeys([])));
    $all = lockingSelects(fn () => inSchool($f['school'], fn () => app(RebuildMonthlySummaries::class)->all()));

    expect($some[0] ?? null)->toBe(SyncCounter::LOCK)
        ->and($all[0] ?? null)->toBe(SyncCounter::LOCK);
});
