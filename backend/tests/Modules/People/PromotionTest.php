<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\PromoteYear;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\PromotionSkip;
use App\Modules\People\StudentStatus;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * 2026 (current) with V-A, V-B and IV-A; 2027 with VI-A, VI-B.
 *
 * @return array{y26: AcademicYear, y27: AcademicYear, six: SchoolClass, va: Section, vb: Section, iva: Section, via: Section, vib: Section}
 */
function promotionSetup(): array
{
    $y26 = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $y27 = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $four = SchoolClass::factory()->create(['name' => 'IV', 'position' => 6]);
    $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);

    return [
        'y26' => $y26, 'y27' => $y27, 'six' => $six,
        'va' => sectionIn($y26, $five, 'A'), 'vb' => sectionIn($y26, $five, 'B'), 'iva' => sectionIn($y26, $four, 'A'),
        'via' => sectionIn($y27, $six, 'A'), 'vib' => sectionIn($y27, $six, 'B'),
    ];
}

function enrolIn(Section $section, string $on = '2026-03-01'): Student
{
    $student = Student::factory()->create();
    app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse($on));

    return $student;
}

function enrolmentOf(Student $student, AcademicYear $year): ?Enrolment
{
    return Enrolment::query()->where('student_id', $student->id)->where('academic_year_id', $year->id)->first();
}

/**
 * @param  array{va: Section, vb: Section, via: Section, vib: Section}  $s
 * @return array<string, string>
 */
function promotionMap(array $s): array
{
    return [$s['va']->id => $s['via']->id, $s['vb']->id => $s['vib']->id];
}

it('promotes mapped sections and keeps last year intact', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $inA = enrolIn($s['va']);
        $inB = enrolIn($s['vb']);
        $moved = enrolIn($s['va']);
        app(ChangeSection::class)->handle(enrolmentOf($moved, $s['y26']) ?? throw new LogicException, $s['vb'], CarbonImmutable::parse('2026-07-01'));
        // A leaver, as the Action leaves one: the enrolment is closed on the leaving date.
        $left = enrolIn($s['va']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-05-31'], $left);
        $leftEnrolment = enrolmentOf($left, $s['y26']) ?? throw new LogicException;
        expect($leftEnrolment->status)->toBe(EnrolmentStatus::Left);
        $unmapped = enrolIn($s['iva']);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s))->count())->toBe(3);

        foreach ([[$inA, $s['via']], [$inB, $s['vib']], [$moved, $s['vib']]] as [$student, $target]) {
            $old = enrolmentOf($student, $s['y26']);
            $new = enrolmentOf($student, $s['y27']);
            expect($old?->status)->toBe(EnrolmentStatus::Completed)
                ->and($old?->left_on?->toDateString())->toBe('2026-12-15')
                ->and($old?->placements()->whereNull('ends_on')->exists())->toBeFalse()
                ->and($old?->placements()->orderByDesc('starts_on')->first()?->ends_on?->toDateString())->toBe('2026-12-15')
                ->and($new?->status)->toBe(EnrolmentStatus::Active)
                ->and($new?->class_id)->toBe($s['six']->id)
                ->and($new?->joined_on->toDateString())->toBe('2027-03-01')
                ->and($new?->currentPlacement?->section_id)->toBe($target->id)
                ->and($new?->currentPlacement?->starts_on->toDateString())->toBe('2027-03-01');
        }

        // Last year's history stays true: the mid-year move keeps both placements.
        $movedOld = Enrolment::query()->where('student_id', $moved->id)->where('academic_year_id', $s['y26']->id)->firstOrFail();
        expect(EnrolmentPlacement::query()->where('enrolment_id', $movedOld->id)->orderBy('starts_on')->get()
            ->map(fn (EnrolmentPlacement $p): array => [$p->section_id, $p->starts_on->toDateString(), $p->ends_on?->toDateString()])->all())
            ->toBe([[$s['va']->id, '2026-03-01', '2026-06-30'], [$s['vb']->id, '2026-07-01', '2026-12-15']]);

        // A student who left, and one in an unmapped section, are not promoted.
        expect(enrolmentOf($left, $s['y27']))->toBeNull()
            ->and($leftEnrolment->refresh()->status)->toBe(EnrolmentStatus::Left)
            ->and(enrolmentOf($unmapped, $s['y27']))->toBeNull()
            ->and(enrolmentOf($unmapped, $s['y26'])?->status)->toBe(EnrolmentStatus::Active);

        // Running it again promotes nobody.
        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s))->count())->toBe(0);
    });
});

it('does not promote a student who is not active, whatever their enrolment says', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $stays = enrolIn($s['va']);
        // A state no Action produces (leaving closes the enrolment), but one a direct write or an import can.
        $gone = enrolIn($s['va']);
        Student::query()->findOrFail($gone->id)->forceFill(['status' => StudentStatus::Left])->save();

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s))->count())->toBe(1)
            ->and(enrolmentOf($stays, $s['y27']))->not->toBeNull()
            ->and(enrolmentOf($gone, $s['y27']))->toBeNull()
            ->and(enrolmentOf($gone, $s['y26'])?->status)->toBe(EnrolmentStatus::Active);
    });
});

it('refuses to promote into an earlier, overlapping, closed or the same year, before any write', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $student = enrolIn($s['va']);
        $inNext = Student::factory()->create();
        app(EnrolStudent::class)->handle($inNext, $s['via'], CarbonImmutable::parse('2027-03-01'));
        $closed = AcademicYear::factory()->closed()->create(['name' => '2028', 'starts_on' => '2028-03-01', 'ends_on' => '2028-12-15']);
        $closedSection = Section::factory()->create(['academic_year_id' => $closed->id, 'class_id' => $s['six']->id, 'name' => 'A']);

        foreach ([
            // The arguments swapped: with a matching map this used to complete 2027 and enrol everyone in 2026.
            'to|people.promotion.to_not_later' => [$s['y27'], $s['y26'], [$s['via']->id => $s['va']->id]],
            'to|people.promotion.to_closed' => [$s['y26'], $closed, [$s['va']->id => $closedSection->id]],
            'map|people.promotion.map_invalid' => [$s['y26'], $s['y26'], [$s['va']->id => $s['vb']->id]],
        ] as $expected => [$from, $to, $map]) {
            $error = null;
            try {
                app(PromoteYear::class)->handle($from, $to, $map);
            } catch (FieldError $e) {
                $error = $e;
            }
            expect($error === null ? null : $error->field.'|'.$error->messageKey)->toBe($expected)
                ->and(__($error->messageKey ?? ''))->not->toBe($error?->messageKey);
        }

        expect(enrolmentOf($student, $s['y26'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(enrolmentOf($inNext, $s['y27'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(Enrolment::query()->count())->toBe(2);
    });
});

it('leaves a student who is already enrolled in the next year as they are', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $ahead = enrolIn($s['va']);
        // Enrolled for 2027 by hand already, in another section than the map would choose.
        app(EnrolStudent::class)->handle($ahead, $s['vib'], CarbonImmutable::parse('2027-03-01'));
        $other = enrolIn($s['va']);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s))->count())->toBe(1)
            ->and(enrolmentOf($other, $s['y27'])?->currentPlacement?->section_id)->toBe($s['via']->id)
            ->and(enrolmentOf($ahead, $s['y26'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(enrolmentOf($ahead, $s['y27'])?->currentPlacement?->section_id)->toBe($s['vib']->id)
            ->and(Enrolment::query()->where('student_id', $ahead->id)->count())->toBe(2);
    });
});

it('ends every open placement of an enrolment it completes', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $student = enrolIn($s['va']);
        $enrolment = enrolmentOf($student, $s['y26']) ?? throw new LogicException;
        // A placement that starts after the year ended (older data; ChangeSection refuses the date now).
        EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->firstOrFail()->forceFill(['ends_on' => '2026-12-20'])->save();
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['vb']->id, 'starts_on' => '2026-12-21']);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s))->count())->toBe(1)
            ->and($enrolment->refresh()->status)->toBe(EnrolmentStatus::Completed)
            ->and(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->count())->toBe(0)
            // The one covering the year's last day ends on it; the stray one cannot end before it starts, so it
            // ends on its own first day.
            ->and(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get()->map(fn (EnrolmentPlacement $p): ?string => $p->ends_on?->toDateString())->all())
            ->toBe(['2026-12-15', '2026-12-21'])
            // Promoted from the section they were in on the year's last day.
            ->and(enrolmentOf($student, $s['y27'])?->currentPlacement?->section_id)->toBe($s['via']->id);
    });
});

it('skips excepted students', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $promoted = enrolIn($s['va']);
        $repeater = enrolIn($s['va']);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), [$repeater->id])->count())->toBe(1)
            ->and(enrolmentOf($promoted, $s['y27']))->not->toBeNull()
            ->and(enrolmentOf($repeater, $s['y27']))->toBeNull()
            ->and(enrolmentOf($repeater, $s['y26'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(enrolmentOf($repeater, $s['y26'])?->currentPlacement?->section_id)->toBe($s['va']->id);
    });
});

it('refuses a map whose sections are not of the two years, before any write', function (): void {
    [$school, $other] = twoSchools();

    // A real section of another school answers like an unknown id, as a key and as a value.
    $foreign = inSchool($other, fn (): string => Section::factory()->create()->id);

    inSchool($school, function () use ($foreign): void {
        $s = promotionSetup();
        $student = enrolIn($s['va']);

        foreach ([
            [$s['via']->id => $s['via']->id],            // key not a section of $from
            [$s['va']->id => $s['vb']->id],              // value not a section of $to
            ['not-a-uuid' => $s['via']->id],
            [$s['va']->id => '0198a000-0000-7000-8000-000000000000'],
            [$foreign => $s['via']->id],
            [$s['va']->id => $foreign],
        ] as $map) {
            $error = null;
            try {
                app(PromoteYear::class)->handle($s['y26'], $s['y27'], $map);
            } catch (FieldError $e) {
                $error = $e;
            }
            expect($error?->field)->toBe('map')
                ->and(__($error->messageKey ?? ''))->not->toBe($error?->messageKey);
        }

        expect(enrolmentOf($student, $s['y26'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(enrolmentOf($student, $s['y27']))->toBeNull();
    });
});

it('treats a malformed excepted id like an unknown one', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        enrolIn($s['va']);
        enrolIn($s['vb']);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), ['x', '0198a000-0000-7000-8000-000000000000'])->count())->toBe(2);
    });
});

it('skips a voided enrolment, and is not held back by a voided one in the next year', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $voided = enrolIn($s['va']);
        $voidedEnrolment = enrolmentOf($voided, $s['y26']) ?? throw new LogicException;
        app(VoidEnrolment::class)->handle($voidedEnrolment, CarbonImmutable::parse('2026-03-01'));

        // Enrolled in 2027 by mistake, and voided: promotion still takes this one.
        $ahead = enrolIn($s['va']);
        $wrong = app(EnrolStudent::class)->handle($ahead, $s['vib'], CarbonImmutable::parse('2027-03-01'));
        app(VoidEnrolment::class)->handle($wrong, CarbonImmutable::parse('2027-03-01'));

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s))->count())->toBe(1)
            ->and(Enrolment::query()->findOrFail($voidedEnrolment->id)->status)->toBe(EnrolmentStatus::Void)
            ->and(Enrolment::query()->where('student_id', $voided->id)->count())->toBe(1)
            ->and(Enrolment::query()->where('student_id', $ahead->id)->where('academic_year_id', $s['y27']->id)->where('status', EnrolmentStatus::Active)->first()?->class_id)
            ->toBe($s['six']->id);
    });
});

it('refuses a map into a voided section, before any write', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $student = enrolIn($s['va']);
        app(VoidSection::class)->handle($s['via']);

        expect(refusedWith(fn () => app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s))))->toBe('map|people.promotion.section_void')
            ->and(enrolmentOf($student, $s['y26'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(enrolmentOf($student, $s['y27']))->toBeNull();
    });
});

it('returns the students it promoted and the ones it skipped, each with the reason (M12)', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $promoted = enrolIn($s['va']);
        $unmapped = enrolIn($s['iva']);
        $ahead = enrolIn($s['va']);
        app(EnrolStudent::class)->handle($ahead, $s['vib'], CarbonImmutable::parse('2027-03-01'));
        $gone = enrolIn($s['vb']);
        Student::query()->findOrFail($gone->id)->forceFill(['status' => StudentStatus::Left])->save();
        // Placed until October only: no placement on the year's last day (older data; no Action leaves this).
        $unplaced = enrolIn($s['va']);
        EnrolmentPlacement::query()->where('enrolment_id', enrolmentOf($unplaced, $s['y26'])?->id)->firstOrFail()->forceFill(['ends_on' => '2026-10-31'])->save();
        $repeater = enrolIn($s['va']);
        // Leaving on a day recorded in advance, within the year: still here, and not going on to the next.
        $leaving = enrolIn($s['va']);
        Enrolment::query()->findOrFail(enrolmentOf($leaving, $s['y26'])?->id)->forceFill(['leaving_on' => '2026-12-10'])->save();
        // Left the school: their enrolment is closed, so they are not this year's to promote, nor skipped.
        $left = enrolIn($s['va']);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-05-31'], $left);

        $result = app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), [$repeater->id]);

        expect($result->count())->toBe(1)
            ->and($result->promoted)->toBe([$promoted->id => $s['via']->id]);
        $skipped = $result->skipped;
        ksort($skipped);
        $expected = [
            $unmapped->id => PromotionSkip::Unmapped,
            $ahead->id => PromotionSkip::AlreadyEnrolled,
            $gone->id => PromotionSkip::NotActive,
            $unplaced->id => PromotionSkip::NotPlaced,
            $leaving->id => PromotionSkip::Leaving,
        ];
        ksort($expected);
        expect($skipped)->toBe($expected);

        // Every reason has a label.
        foreach (PromotionSkip::cases() as $reason) {
            expect(__($reason->labelKey()))->not->toBe($reason->labelKey());
        }

        // Run again: those promoted are done, the others are still skipped for the same reasons.
        $again = app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), [$repeater->id]);
        expect($again->count())->toBe(0)
            ->and(count($again->skipped))->toBe(5)
            // Left where they were: still active in the old year, with their day.
            ->and(enrolmentOf($leaving, $s['y26'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(enrolmentOf($leaving, $s['y27']))->toBeNull();
    });
});

it('promotes from an explicit date within the next year, and refuses one outside it before any write', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $student = enrolIn($s['va']);

        foreach (['2027-02-28', '2027-12-16', '2026-12-15'] as $outside) {
            expect(refusedWith(fn () => app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), [], CarbonImmutable::parse($outside))))
                ->toBe('on|people.promotion.date_outside_year');
        }
        expect(enrolmentOf($student, $s['y27']))->toBeNull()
            ->and(enrolmentOf($student, $s['y26'])?->status)->toBe(EnrolmentStatus::Active);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), [], CarbonImmutable::parse('2027-03-10'))->count())->toBe(1)
            ->and(enrolmentOf($student, $s['y27'])?->joined_on->toDateString())->toBe('2027-03-10')
            ->and(enrolmentOf($student, $s['y27'])?->currentPlacement?->starts_on->toDateString())->toBe('2027-03-10')
            // Last year still ends on its own last day.
            ->and(enrolmentOf($student, $s['y26'])?->left_on?->toDateString())->toBe('2026-12-15');
    });
});

it('checks the two years and the date on their own, as the promotion does', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $closed = AcademicYear::factory()->closed()->create(['name' => '2028', 'starts_on' => '2028-03-01', 'ends_on' => '2028-12-15']);

        expect(refusedWith(fn () => PromoteYear::checkYears($s['y27'], $s['y26'])))->toBe('to|people.promotion.to_not_later')
            ->and(refusedWith(fn () => PromoteYear::checkYears($s['y26'], $s['y26'])))->toBe('to|people.promotion.to_not_later')
            ->and(refusedWith(fn () => PromoteYear::checkYears($s['y26'], $closed)))->toBe('to|people.promotion.to_closed')
            ->and(refusedWith(fn () => PromoteYear::checkYears($s['y26'], $s['y27'])))->toBeNull()
            ->and(refusedWith(fn () => PromoteYear::checkJoinDay($s['y27'], CarbonImmutable::parse('2028-03-01'))))->toBe('on|people.promotion.date_outside_year')
            ->and(refusedWith(fn () => PromoteYear::checkJoinDay($s['y27'], CarbonImmutable::parse('2027-12-15'))))->toBeNull();
    });
});

it('previews the promotion by the same rule, writing nothing', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $inA = enrolIn($s['va']);
        $inB = enrolIn($s['vb']);
        $unmapped = enrolIn($s['iva']);
        $repeater = enrolIn($s['va']);
        $before = [Enrolment::query()->count(), EnrolmentPlacement::query()->count(), count(dbRows('select id from audit_events'))];

        $preview = app(PromoteYear::class)->preview($s['y26'], $s['y27'], promotionMap($s), [$repeater->id]);
        $promoted = $preview->promoted;
        ksort($promoted);
        $expected = [$inA->id => $s['via']->id, $inB->id => $s['vib']->id];
        ksort($expected);

        expect([Enrolment::query()->count(), EnrolmentPlacement::query()->count(), count(dbRows('select id from audit_events'))])->toBe($before)
            ->and($promoted)->toBe($expected)
            ->and($preview->count())->toBe(2)
            ->and($preview->skipped)->toBe([$unmapped->id => PromotionSkip::Unmapped]);

        // The same refusals as the run.
        expect(refusedWith(fn () => app(PromoteYear::class)->preview($s['y26'], $s['y27'], [])))->toBe('map|people.promotion.map_invalid')
            ->and(refusedWith(fn () => app(PromoteYear::class)->preview($s['y26'], $s['y27'], promotionMap($s), [], CarbonImmutable::parse('2026-12-01'))))->toBe('on|people.promotion.date_outside_year');

        $run = app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), [$repeater->id]);
        expect($run->promoted)->toBe($preview->promoted)
            ->and($run->skipped)->toBe($preview->skipped);
    });
});

it('turns an enrolment racing the run into a refusal to check again, having promoted no one (fix N3)', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $first = enrolIn($s['va']);
        $second = enrolIn($s['va']);
        expect(app(PromoteYear::class)->preview($s['y26'], $s['y27'], promotionMap($s))->count())->toBe(2);

        // The second candidate is enrolled into the next year after the run has read who is there.
        raceEnrolmentInto($s['via'], $second);

        expect(refusedWith(fn () => app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s))))->toBe('promotion|people.promotion.changed_meanwhile')
            ->and(enrolmentOf($first, $s['y27']))->toBeNull()
            ->and(enrolmentOf($second, $s['y27']))->toBeNull()
            ->and(enrolmentOf($first, $s['y26'])?->status)->toBe(EnrolmentStatus::Active);
    });
});
