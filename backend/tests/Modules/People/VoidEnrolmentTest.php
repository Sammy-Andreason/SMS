<?php

declare(strict_types=1);

use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\Support\AllowEnrolmentChange;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/*
 * VoidEnrolment asks People's EnrolmentChangeGate (design 4.3) right after it locks the enrolment, before it writes
 * anything: a refusal leaves the enrolment and its placement as they were. People's own gate allows every void; a
 * feature module binds its own (Fees: EnrolmentGateTest).
 */

/** Pema enrolled from March in V-A of a current 2026 year, in the current school. */
function vgEnrolment(): Enrolment
{
    ['year' => $year, 'five' => $five] = yearAndClassV();

    return app(EnrolStudent::class)->handle(Student::factory()->create(), sectionIn($year, $five, 'A'), CarbonImmutable::parse('2026-03-01'));
}

/** A gate that refuses every void and remembers what it was asked about, as it was then. */
final class RefusingGate implements EnrolmentChangeGate
{
    /** @var list<array{string, string}> enrolment id, status */
    public array $asked = [];

    public function refusalToVoid(Enrolment $enrolment): FieldError
    {
        $this->asked[] = [$enrolment->id, $enrolment->status->value];

        return new FieldError('enrolment', 'people.enrolment.not_found');
    }

    public function refusalToMoveJoiningDay(Enrolment $enrolment, CarbonImmutable $to): ?FieldError
    {
        return null;
    }
}

it('asks the gate about the enrolment as it is stored, and a refusal writes nothing', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $enrolment = vgEnrolment();
        $gate = new RefusingGate;
        app()->instance(EnrolmentChangeGate::class, $gate);

        // The caller's copy is stale: the gate is asked about the row read again under the lock.
        $enrolment->status = EnrolmentStatus::Left;
        expect(refusedWith(fn () => app(VoidEnrolment::class)->handle($enrolment)))->toBe('enrolment|people.enrolment.not_found')
            ->and($gate->asked)->toBe([[$enrolment->id, 'active']])
            ->and(Enrolment::query()->findOrFail($enrolment->id)->status)->toBe(EnrolmentStatus::Active)
            ->and(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->count())->toBe(1);
    });
});

it('does not ask the gate about an enrolment already void', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $enrolment = vgEnrolment();
        app(VoidEnrolment::class)->handle($enrolment);
        $gate = new RefusingGate;
        app()->instance(EnrolmentChangeGate::class, $gate);

        app(VoidEnrolment::class)->handle($enrolment);
        expect($gate->asked)->toBe([]);
    });
});

it('People\'s own gate allows every void', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $enrolment = vgEnrolment();

        expect((new AllowEnrolmentChange)->refusalToVoid($enrolment))->toBeNull();
    });
});
