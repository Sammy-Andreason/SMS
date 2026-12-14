<?php

declare(strict_types=1);

use App\Modules\Discipline\Actions\AcknowledgeNote;
use App\Modules\Discipline\Actions\AddNote;
use App\Modules\Discipline\Actions\WithdrawNote;
use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\Discipline\Queries\NoteVisibility;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ActsInSchool;
use Tests\Support\DisciplineFixture;

beforeEach(function (): void {
    Mail::fake();
});

afterEach(function (): void {
    ActsInSchool::none();
    Carbon::setTestNow();
});

/**
 * Adds a note about Karma (or $student) as the person signed in.
 *
 * @param  array<string, mixed>  $overrides
 */
function disciplineAdd(DisciplineFixture $f, array $overrides = [], ?string $student = null): DisciplineNote
{
    return app(AddNote::class)->handle(Student::query()->findOrFail($student ?? $f->karma), DisciplineFixture::input($overrides));
}

/** The code of the Problem (or the field and key of the FieldError) $action refused with, or null. */
function disciplineRefusal(Closure $action): ?string
{
    try {
        $action();
    } catch (Problem $problem) {
        return $problem->getStatusCode().' '.$problem->problemCode;
    } catch (FieldError $error) {
        return $error->field.'|'.$error->messageKey;
    }

    return null;
}

/**
 * The inbox notices of $type, as "kind:recipient title / body", sorted.
 *
 * @return list<string>
 */
function disciplineInbox(string $type): array
{
    $rows = InboxNotification::query()->where('type', $type)->get()
        ->map(fn (InboxNotification $n): string => "{$n->recipient_kind->value}:{$n->recipient_id} {$n->title} / {$n->body}")
        ->sort()->values()->all();

    return array_values($rows);
}

/**
 * The note ids $access sees, sorted.
 *
 * @return list<string>
 */
function disciplineVisible(AccessContext $access): array
{
    return array_values(array_filter(NoteVisibility::for($access)->orderBy('discipline_notes.id')->pluck('discipline_notes.id')->all(), 'is_string'));
}

it('adds a note for today or the last school day and refuses another day', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('dawa@example.com');

    $today = disciplineAdd($f);
    // Monday: the last school day is Friday 6 November.
    $friday = disciplineAdd($f, ['day' => '2026-11-06']);

    expect($today->day->toDateString())->toBe('2026-11-09')
        ->and($today->author_staff_id)->toBe($f->dawa)
        ->and($today->student_id)->toBe($f->karma)
        ->and($today->category->value)->toBe('homework')
        ->and($friday->day->toDateString())->toBe('2026-11-06');

    foreach (['2026-11-07', '2026-11-05', '2026-11-10', '2026-11-02'] as $day) {
        expect(disciplineRefusal(fn () => disciplineAdd($f, ['day' => $day])))->toBe('422 discipline.day_not_allowed');
    }
    expect(disciplineRefusal(fn () => disciplineAdd($f, ['day' => 'yesterday'])))->toBe('day|discipline.note.day_invalid')
        ->and(DisciplineNote::query()->count())->toBe(2);
});

it('refuses a note under ten characters', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('dawa@example.com');

    expect(disciplineRefusal(fn () => disciplineAdd($f, ['what_happened' => ' Too short '])))->toBe('what_happened|discipline.note.what_happened_length')
        ->and(disciplineRefusal(fn () => disciplineAdd($f, ['what_happened' => str_repeat('a', 2001)])))->toBe('what_happened|discipline.note.what_happened_length')
        ->and(disciplineRefusal(fn () => disciplineAdd($f, ['category' => 'talking'])))->toBe('category|discipline.note.category_invalid')
        ->and(disciplineRefusal(fn () => disciplineAdd($f, ['action_taken' => 'caned'])))->toBe('action_taken|discipline.note.action_taken_invalid')
        ->and(disciplineRefusal(fn () => disciplineAdd($f, ['severity' => 'grave'])))->toBe('severity|discipline.note.severity_invalid')
        ->and(disciplineRefusal(fn () => disciplineAdd($f, ['what_happened' => str_repeat('a', 10)])))->toBeNull()
        ->and(disciplineRefusal(fn () => disciplineAdd($f, ['what_happened' => str_repeat('a', 2000)])))->toBeNull();

    // A student not enrolled this year is not a current student.
    $gone = inSchool($a, fn (): string => Student::factory()->create()->id);
    ActsInSchool::signedIn($a, $f->user('dawa@example.com'));
    expect(disciplineRefusal(fn () => disciplineAdd($f, [], $gone)))->toBe('student_id|discipline.note.student_not_current');
});

it('tells the guardians and the student with a login, the class facilitator when not the author, and the principal for a serious note', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    // Karma signs in, so she has a login and a phone.
    $karmaUser = $f->user('karma@example.com');
    inSchool($a, fn () => DeviceToken::factory()->create(['user_id' => $karmaUser->id, 'token' => 'karma-phone']));

    // The principal writes a serious note: the family, the class facilitator Dawa and the other principal Choki.
    $f->actAs('ugyen@example.com');
    $note = disciplineAdd($f, ['severity' => 'serious', 'category' => 'bullying', 'what_happened' => 'Pushed a younger child off the bench.']);

    $family = 'Bullying, 9 Nov 2026. Pushed a younger child off the bench.';
    expect(disciplineInbox('discipline.note_added'))->toBe(collect([
        "guardian:{$f->pema} Serious discipline note: Karma / {$family}",
        "guardian:{$f->dorji} Serious discipline note: Karma / {$family}",
        "student:{$f->karma} A note on your discipline record / Bullying, 9 Nov 2026.",
        "staff:{$f->dawa} Discipline note for Karma Wangmo / Bullying, recorded by Ugyen Tshering.",
    ])->sort()->values()->all())
        ->and(disciplineInbox('discipline.serious_note'))->toBe(["staff:{$f->choki} Serious discipline note / Karma Wangmo, V · A: Bullying."]);

    $row = InboxNotification::query()->where('recipient_id', $f->pema)->firstOrFail();
    expect($row->target_kind)->toBe('discipline.note')
        ->and($row->target_id)->toBe($note->id)
        ->and($row->student_id)->toBe($f->karma);

    // The push carries the type, the school and the note's id; never the note.
    $pushes = fakePush()->sent();
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]['message']->recordId)->toBe($note->id);
    $payload = serialize($pushes[0]['message']);
    expect(str_contains($payload, 'bench'))->toBeFalse()
        ->and(str_contains($payload, 'Karma'))->toBeFalse();

    // The class facilitator writes a minor note: the family only, nobody else.
    $f->actAs('dawa@example.com');
    disciplineAdd($f);
    inSchool($a, function () use ($f): void {
        expect(InboxNotification::query()->where('recipient_id', $f->dawa)->count())->toBe(1)
            ->and(InboxNotification::query()->where('type', 'discipline.serious_note')->count())->toBe(1)
            ->and(InboxNotification::query()->where('recipient_id', $f->pema)->latest('id')->firstOrFail()->title)->toBe('Discipline note: Karma');
    });
});

it('shows the full record to the class facilitator and the principal, and only their own notes to other staff', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('dawa@example.com');
    $byDawa = disciplineAdd($f)->id;
    $f->actAs('sonam@example.com');
    // Sonam writes about Karma (not in her section) and about Tashi (in her section).
    $sonamOnKarma = disciplineAdd($f)->id;
    $sonamOnTashi = disciplineAdd($f, [], $f->tashi)->id;
    $f->actAs('ugyen@example.com');
    $ugyenOnTashi = disciplineAdd($f, [], $f->tashi)->id;

    $dawa = $f->actAs('dawa@example.com');
    // Dawa: Karma's whole record (her section), and nothing of Tashi's.
    expect(disciplineVisible(AccessContext::require('discipline.note.create')))->toEqualCanonicalizing([$byDawa, $sonamOnKarma]);

    $f->actAs('sonam@example.com');
    expect(disciplineVisible(AccessContext::require('discipline.note.create')))->toEqualCanonicalizing([$sonamOnKarma, $sonamOnTashi, $ugyenOnTashi]);

    $f->actAs('ugyen@example.com');
    expect(disciplineVisible(AccessContext::require('discipline.note.create')))->toEqualCanonicalizing([$byDawa, $sonamOnKarma, $sonamOnTashi, $ugyenOnTashi]);

    // A parent sees their current child's notes; the student their own; an access with nothing sees nothing.
    $f->actAs('kinley@example.com');
    expect(disciplineVisible(AccessContext::require('discipline.note.view_child')))->toEqualCanonicalizing([$sonamOnTashi, $ugyenOnTashi]);
    $f->actAs('karma@example.com');
    expect(disciplineVisible(AccessContext::require('discipline.note.view_self')))->toEqualCanonicalizing([$byDawa, $sonamOnKarma]);
    expect(disciplineVisible(AccessContext::none($dawa->id, app(PermissionRegistry::class))))->toBe([]);
});

it('lets a parent read their child\'s notes, acknowledge once and reply once', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('dawa@example.com');
    $note = disciplineAdd($f);
    $other = disciplineAdd($f, [], $f->tashi);

    $f->actAs('dorji@example.com');
    expect(disciplineRefusal(fn () => app(AcknowledgeNote::class)->handle($note, str_repeat('a', 1001))))->toBe('reply|discipline.note.reply_too_long');
    app(AcknowledgeNote::class)->handle($note, '  We spoke to her at home.  ');
    // Once only: a second acknowledgement (with or without a reply) is refused.
    expect(disciplineRefusal(fn () => app(AcknowledgeNote::class)->handle($note, 'Another reply')))->toBe('409 discipline.already_acknowledged');
    $f->actAs('pema@example.com');
    expect(disciplineRefusal(fn () => app(AcknowledgeNote::class)->handle($note, null)))->toBe('409 discipline.already_acknowledged')
        // Not her child's note: as if it did not exist.
        ->and(disciplineRefusal(fn () => app(AcknowledgeNote::class)->handle($other, null)))->toBe('404 resource.not_found');

    inSchool($a, function () use ($f, $note): void {
        $stored = DisciplineNote::query()->findOrFail($note->id);
        expect($stored->acknowledged_at?->toIso8601String())->toBe('2026-11-09T04:00:00+00:00')
            ->and($stored->acknowledged_by_guardian_id)->toBe($f->dorji)
            ->and($stored->parent_reply)->toBe('We spoke to her at home.')
            ->and(disciplineInbox('discipline.note_acknowledged'))
            ->toBe(["staff:{$f->dawa} Dorji Wangchuk read the discipline note / Karma Wangmo, Homework not done. Reply: \"We spoke to her at home.\""]);
    });
});

it('lets the author or the principal withdraw with a reason; the parent sees it withdrawn', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('dawa@example.com');
    $mine = disciplineAdd($f);
    $f->actAs('sonam@example.com');
    $sonams = disciplineAdd($f);

    // Sonam may not see Dawa's note on Karma (not Sonam's class): not found (M5).
    expect(disciplineRefusal(fn () => app(WithdrawNote::class)->handle($mine, 'Mine now')))->toBe('404 resource.not_found');

    // Dawa did not write Sonam's note, though Dawa sees it as Karma's class facilitator; a reason is needed.
    $f->actAs('dawa@example.com');
    expect(disciplineRefusal(fn () => app(WithdrawNote::class)->handle($sonams, 'Wrong child')))->toBe('403 discipline.not_yours')
        ->and(disciplineRefusal(fn () => app(WithdrawNote::class)->handle($mine, '   ')))->toBe('reason|discipline.note.withdraw_reason_required');

    app(WithdrawNote::class)->handle($mine, 'Recorded for the wrong day');
    expect(disciplineRefusal(fn () => app(WithdrawNote::class)->handle($mine, 'Again')))->toBe('409 discipline.withdrawn');

    // The principal may withdraw anyone's note.
    $f->actAs('ugyen@example.com');
    app(WithdrawNote::class)->handle($sonams, 'Sorted out with the family');

    // A withdrawn note cannot be acknowledged.
    $f->actAs('pema@example.com');
    expect(disciplineRefusal(fn () => app(AcknowledgeNote::class)->handle($mine, null)))->toBe('409 discipline.withdrawn');

    inSchool($a, function () use ($f, $mine): void {
        $stored = DisciplineNote::query()->findOrFail($mine->id);
        expect($stored->withdrawn_at)->not->toBeNull()
            ->and($stored->withdrawn_by_staff_id)->toBe($f->dawa)
            ->and($stored->withdraw_reason)->toBe('Recorded for the wrong day')
            // The note stays.
            ->and(DisciplineNote::query()->count())->toBe(2);

        $audit = AuditEvent::query()->where('action', 'discipline.note.withdrawn')->where('subject_id', $mine->id)->sole();
        expect($audit->reason)->toBe('Recorded for the wrong day')
            ->and(AuditEvent::query()->where('action', 'discipline.note.updated')->where('subject_id', $mine->id)->sole()->reason)->toBe('Recorded for the wrong day');

        expect(InboxNotification::query()->where('type', 'discipline.note_withdrawn')->where('recipient_id', $f->pema)->count())->toBe(2)
            ->and(InboxNotification::query()->where('type', 'discipline.note_withdrawn')->where('recipient_id', $f->pema)->oldest('id')->firstOrFail()->title)
            ->toBe('Discipline note withdrawn: Karma');
    });

    expect(app(CurrentSchool::class)->id())->toBe($a->id);
});

it('hides the notes of a child whose link ended or who has left the school (S150)', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $notes = inSchool($a, function () use ($f): array {
        // Kinley stays a parent through Tashi. Her link to Karma ended, and her second child Dechen has left.
        GuardianStudent::factory()->create([
            'guardian_id' => $f->kinley, 'student_id' => $f->karma,
            'ended_at' => now(), 'ended_by_user_id' => User::factory()->create()->id, 'end_reason' => 'Moved away',
        ]);
        $dechen = Student::factory()->create(['first_name' => 'Dechen', 'last_name' => 'Dorji']);
        GuardianStudent::factory()->create(['guardian_id' => $f->kinley, 'student_id' => $dechen->id]);
        $dechen->forceFill(['status' => StudentStatus::Left])->save();

        return [
            'tashi' => DisciplineNote::factory()->create(['student_id' => $f->tashi, 'author_staff_id' => $f->sonam]),
            'karma' => DisciplineNote::factory()->create(['student_id' => $f->karma, 'author_staff_id' => $f->dawa]),
            'dechen' => DisciplineNote::factory()->create(['student_id' => $dechen->id, 'author_staff_id' => $f->dawa]),
        ];
    });

    $f->actAs('kinley@example.com');

    expect(disciplineVisible(AccessContext::require('discipline.note.view_child')))->toBe([$notes['tashi']->id])
        ->and(NoteVisibility::forFamily(AccessContext::require('discipline.note.view_child'))->pluck('id')->all())->toBe([$notes['tashi']->id])
        ->and(disciplineRefusal(fn () => app(AcknowledgeNote::class)->handle($notes['karma'], null)))->toBe('404 resource.not_found')
        ->and(disciplineRefusal(fn () => app(AcknowledgeNote::class)->handle($notes['dechen'], null)))->toBe('404 resource.not_found')
        ->and(disciplineRefusal(fn () => app(AcknowledgeNote::class)->handle($notes['tashi'], null)))->toBeNull();
});

it('needs a school to add, withdraw or acknowledge a note', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('ugyen@example.com');
    $note = disciplineAdd($f);
    $karma = Student::query()->findOrFail($f->karma);
    app(CurrentSchool::class)->clear();

    expect(fn () => app(AddNote::class)->handle($karma, DisciplineFixture::input()))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(WithdrawNote::class)->handle($note, 'No school'))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(AcknowledgeNote::class)->handle($note, null))->toThrow(MissingSchoolContext::class);
});

it('audits a withdrawal with when, by whom and why, and leaves the note as saved', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('dawa@example.com');
    $note = disciplineAdd($f);

    app(WithdrawNote::class)->handle($note, 'Recorded for the wrong day');

    // The note in hand is the saved one: nothing in it is left to save.
    expect($note->isDirty())->toBeFalse()
        ->and($note->withdraw_reason)->toBe('Recorded for the wrong day');
    inSchool($a, fn () => expect(AuditEvent::query()->where('action', 'discipline.note.withdrawn')->where('subject_id', $note->id)->sole()->after)->toEqual([
        'withdrawn_at' => '2026-11-09T04:00:00+00:00',
        'withdrawn_by_staff_id' => $f->dawa,
        'withdraw_reason' => 'Recorded for the wrong day',
    ]));
});

it('tells the family of a withdrawal what was withdrawn and when, the student in their own words', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    // Karma signs in, so the student is part of her family's notices.
    $f->user('karma@example.com');
    $f->actAs('dawa@example.com');
    $note = disciplineAdd($f);

    app(WithdrawNote::class)->handle($note, 'Recorded for the wrong day');

    inSchool($a, fn () => expect(disciplineInbox('discipline.note_withdrawn'))->toBe(collect([
        "guardian:{$f->pema} Discipline note withdrawn: Karma / The Homework not done note of 9 Nov 2026 for Karma was withdrawn by the school.",
        "guardian:{$f->dorji} Discipline note withdrawn: Karma / The Homework not done note of 9 Nov 2026 for Karma was withdrawn by the school.",
        "student:{$f->karma} A note was taken off your discipline record / The Homework not done note of 9 Nov 2026 was withdrawn.",
    ])->sort()->values()->all()));
});

it('leaves the note as saved after an acknowledgement, and tells its author without a reply when there is none', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('dawa@example.com');
    $note = disciplineAdd($f);
    $f->actAs('pema@example.com');

    app(AcknowledgeNote::class)->handle($note, null);

    expect($note->isDirty())->toBeFalse()
        ->and($note->acknowledged_by_guardian_id)->toBe($f->pema);
    inSchool($a, fn () => expect(disciplineInbox('discipline.note_acknowledged'))
        ->toBe(["staff:{$f->dawa} Pema Wangmo read the discipline note / Karma Wangmo, Homework not done."]));
});

it('tells every principal but the author of a serious note, whichever principal wrote it', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $f->actAs('choki@example.com');
    disciplineAdd($f, ['severity' => 'serious']);
    $f->actAs('ugyen@example.com');
    disciplineAdd($f, ['severity' => 'serious']);

    inSchool($a, fn () => expect(disciplineInbox('discipline.serious_note'))->toBe(collect([
        "staff:{$f->ugyen} Serious discipline note / Karma Wangmo, V · A: Homework not done.",
        "staff:{$f->choki} Serious discipline note / Karma Wangmo, V · A: Homework not done.",
    ])->sort()->values()->all()));
});

it('names no section in a serious note about a student not placed in one', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $unplaced = inSchool($a, function () use ($f): Student {
        $placed = Enrolment::query()->where('student_id', $f->karma)->firstOrFail();
        $student = Student::factory()->create(['first_name' => 'Nima', 'last_name' => 'Zangmo']);
        Enrolment::factory()->create([
            'student_id' => $student->id, 'academic_year_id' => $placed->academic_year_id, 'class_id' => $placed->class_id, 'status' => EnrolmentStatus::Active,
        ]);

        return $student;
    });
    $f->actAs('ugyen@example.com');

    disciplineAdd($f, ['severity' => 'serious'], $unplaced->id);

    inSchool($a, fn () => expect(disciplineInbox('discipline.serious_note'))
        ->toBe(["staff:{$f->choki} Serious discipline note / Nima Zangmo, : Homework not done."]));
});
