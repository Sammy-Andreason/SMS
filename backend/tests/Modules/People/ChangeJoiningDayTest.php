<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeJoiningDay;
use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\Livewire\Students\Edit as StudentEdit;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

/*
 * Correcting the day a student joined their class this year (full test walk 1 M5, walk 2 Major 3): students brought in
 * by import all joined on the day of the import, no screen changed it, and fees cannot be billed before it. The
 * enrolment's joining day and the first placement's first day move together; a module that hangs records on the
 * enrolment may refuse (Fees: EnrolmentGateTest).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * In the current 2026 year (1 March to 15 December): a student enrolled in V-A from $joinedOn, and V-B.
 *
 * @return array{enrolment: Enrolment, a: Section, b: Section}
 */
function cjdEnrolment(string $joinedOn = '2026-11-14'): array
{
    ['year' => $year, 'five' => $five] = yearAndClassV();
    $a = sectionIn($year, $five, 'A');

    return ['enrolment' => app(EnrolStudent::class)->handle(Student::factory()->create(), $a, CarbonImmutable::parse($joinedOn)), 'a' => $a, 'b' => sectionIn($year, $five, 'B')];
}

/** @return list<array{0: string, 1: string|null}> each placement's first and last day, in order */
function cjdPlacements(Enrolment $enrolment): array
{
    return array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get()
        ->map(fn (EnrolmentPlacement $p): array => [$p->starts_on->toDateString(), $p->ends_on?->toDateString()])->all());
}

function cjdMove(Enrolment $enrolment, string $to): ?string
{
    return refusedWith(fn () => app(ChangeJoiningDay::class)->handle($enrolment, CarbonImmutable::parse($to)));
}

it('moves the joining day and the first placement\'s first day together, earlier or later, and audits it', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        ['enrolment' => $enrolment] = cjdEnrolment();

        expect(cjdMove($enrolment, '2026-03-02'))->toBeNull()
            // The caller's copy shows what was saved.
            ->and($enrolment->joined_on->toDateString())->toBe('2026-03-02')
            ->and(Enrolment::query()->findOrFail($enrolment->id)->joined_on->toDateString())->toBe('2026-03-02')
            ->and(cjdPlacements($enrolment))->toBe([['2026-03-02', null]])
            ->and(AuditEvent::query()->where('subject_id', $enrolment->id)->where('action', 'like', '%updated')->exists())->toBeTrue();

        // Later again, the year's two ends included; the same day writes nothing.
        expect(cjdMove($enrolment, '2026-12-15'))->toBeNull()
            ->and(cjdMove($enrolment, '2026-03-01'))->toBeNull()
            ->and(cjdPlacements($enrolment))->toBe([['2026-03-01', null]]);
        $events = AuditEvent::query()->where('subject_id', $enrolment->id)->count();
        expect(cjdMove($enrolment, '2026-03-01'))->toBeNull()
            ->and(AuditEvent::query()->where('subject_id', $enrolment->id)->count())->toBe($events);
    });
});

it('refuses a joining day outside the year, after the first section ended, after the leaving day, or of a void enrolment', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        ['enrolment' => $enrolment, 'b' => $b] = cjdEnrolment('2026-04-01');

        expect(cjdMove($enrolment, '2026-02-28'))->toBe('joined_on|people.enrolment.date_outside_year')
            ->and(cjdMove($enrolment, '2026-12-16'))->toBe('joined_on|people.enrolment.date_outside_year');

        // After a section change the first placement has a last day: the joining day may reach it, not pass it, and
        // only the first placement moves.
        app(ChangeSection::class)->handle($enrolment, $b, CarbonImmutable::parse('2026-06-15'));
        expect(cjdPlacements($enrolment))->toBe([['2026-04-01', '2026-06-14'], ['2026-06-15', null]])
            ->and(cjdMove($enrolment, '2026-06-15'))->toBe('joined_on|people.enrolment.joining.after_first_section')
            ->and(cjdMove($enrolment, '2026-06-14'))->toBeNull()
            ->and(cjdPlacements($enrolment))->toBe([['2026-06-14', '2026-06-14'], ['2026-06-15', null]])
            ->and(cjdMove($enrolment, '2026-03-10'))->toBeNull();

        // A leaver's joining day may be put right too, never after the day they left.
        ['enrolment' => $left] = ['enrolment' => app(EnrolStudent::class)->handle(Student::factory()->create(), $b, CarbonImmutable::parse('2026-05-01'))];
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-31'], Student::query()->findOrFail($left->student_id));
        expect(cjdMove($left, '2026-09-01'))->toBe('joined_on|people.enrolment.joining.after_leaving')
            ->and(cjdMove($left, '2026-08-31'))->toBeNull()
            ->and(cjdPlacements($left))->toBe([['2026-08-31', '2026-08-31']])
            ->and(cjdMove($left, '2026-04-01'))->toBeNull()
            ->and(Enrolment::query()->findOrFail($left->id)->left_on?->toDateString())->toBe('2026-08-31');

        // A void enrolment was a mistake: nothing of it is corrected.
        ['enrolment' => $void] = ['enrolment' => app(EnrolStudent::class)->handle(Student::factory()->create(), $b, CarbonImmutable::parse('2026-05-01'))];
        app(VoidEnrolment::class)->handle($void);
        expect(cjdMove($void, '2026-04-01'))->toBe('joined_on|people.enrolment.joining.void')
            ->and(Enrolment::query()->findOrFail($void->id)->joined_on->toDateString())->toBe('2026-05-01');
    });
});

it('asks the gate about the enrolment as stored and the new day, and a refusal writes nothing', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        ['enrolment' => $enrolment] = cjdEnrolment();
        $gate = new class implements EnrolmentChangeGate
        {
            /** @var list<array{string, string, string}> */
            public array $asked = [];

            public function refusalToVoid(Enrolment $enrolment): ?FieldError
            {
                return null;
            }

            public function refusalToMoveJoiningDay(Enrolment $enrolment, CarbonImmutable $to): FieldError
            {
                $this->asked[] = [$enrolment->id, $enrolment->joined_on->toDateString(), $to->toDateString()];

                return new FieldError('joined_on', 'people.enrolment.not_found');
            }
        };
        app()->instance(EnrolmentChangeGate::class, $gate);

        expect(cjdMove($enrolment, '2026-03-02'))->toBe('joined_on|people.enrolment.not_found')
            ->and($gate->asked)->toBe([[$enrolment->id, '2026-11-14', '2026-03-02']])
            ->and(Enrolment::query()->findOrFail($enrolment->id)->joined_on->toDateString())->toBe('2026-11-14')
            ->and(cjdPlacements($enrolment))->toBe([['2026-11-14', null]]);
        // A day People itself refuses never reaches the gate.
        expect(cjdMove($enrolment, '2026-02-01'))->toBe('joined_on|people.enrolment.date_outside_year')
            ->and($gate->asked)->toHaveCount(1);
    });
});

it('changes the joining day on the student edit screen, under Office, and shows a refusal under the field', function (): void {
    [$school] = twoSchools();
    ['enrolment' => $enrolment] = inSchool($school, fn (): array => cjdEnrolment());
    $student = inSchool($school, fn (): Student => Student::query()->findOrFail($enrolment->student_id));
    $stored = fn (): string => inSchool($school, fn (): string => Enrolment::query()->findOrFail($enrolment->id)->joined_on->toDateString());
    ActsInSchool::setupAdmin($school);

    $form = Livewire::test(StudentEdit::class, ['student' => $student])->set('tab', 'office')
        ->assertSee(__('people.students.joined_on_edit_hint'))
        ->assertSet('joinedOn', '2026-11-14');

    // Saving the tab with the day as it is moves nothing.
    $form->set('details.officeRemarks', 'Came from the import')->call('save')->assertHasNoErrors();
    expect($stored())->toBe('2026-11-14');

    $form->set('joinedOn', '2026-03-02')->call('save')->assertHasNoErrors();
    $form->assertSet('joinedOn', '2026-03-02');
    expect($stored())->toBe('2026-03-02');

    // Corrected by someone else behind the open form: saving another Office field does not write the day the form
    // was opened with back, and the form then shows the stored day (review M2).
    inSchool($school, fn () => app(ChangeJoiningDay::class)->handle(Enrolment::query()->findOrFail($enrolment->id), CarbonImmutable::parse('2026-03-09')));
    $form->set('details.officeRemarks', 'Came from the import')->call('save')->assertHasNoErrors();
    $form->assertSet('joinedOn', '2026-03-09');
    expect($stored())->toBe('2026-03-09');
    $form->set('joinedOn', '2026-03-02')->call('save')->assertHasNoErrors();
    expect($stored())->toBe('2026-03-02');

    // A refusal shows under the field, and nothing of the tab is saved with it.
    $form->set('joinedOn', '2026-02-01')->set('details.officeRemarks', 'Not saved')->call('save')
        ->assertHasErrors(['joinedOn' => __('people.enrolment.date_outside_year')]);
    $form->set('joinedOn', 'soon')->call('save')->assertHasErrors(['joinedOn' => __('people.admission.joined_on_invalid')]);
    $form->set('joinedOn', '')->call('save')->assertHasErrors(['joinedOn' => __('people.admission.joined_on_required')]);
    expect($stored())->toBe('2026-03-02')
        ->and(inSchool($school, fn () => Student::query()->findOrFail($student->id)->office_remarks))->toBe('Came from the import');

    // A student with no enrolment this year has no joining day to change.
    $other = inSchool($school, fn (): Student => Student::factory()->create());
    Livewire::test(StudentEdit::class, ['student' => $other])->set('tab', 'office')
        ->assertDontSee(__('people.students.joined_on_edit_hint'))
        ->set('details.officeRemarks', 'No class yet')->call('save')->assertHasNoErrors();
});
