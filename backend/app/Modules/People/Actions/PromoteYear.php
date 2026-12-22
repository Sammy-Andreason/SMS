<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\PromotionMove;
use App\Modules\People\PromotionResult;
use App\Modules\People\PromotionSkip;
use App\Modules\People\StudentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Promotes a year's students section by section, in one transaction. $map takes each $from section id to a $to
 * section id; every key must be a section of $from and every value a section of $to (FieldError 'map' before any
 * write, the same for an unknown, malformed or other-year id; a voided target section is refused on 'map' too, and
 * checked again under a share lock inside the transaction, as the other placing Actions do). $to must start after
 * $from ends and must not be closed (FieldError 'to'): with the two years swapped this would otherwise complete
 * the new year and enrol everyone in the old one, and nothing undoes a promotion. $on, the day the students join
 * $to (its first day when not given), must fall within $to (FieldError 'on'). checkYears() and checkJoinDay()
 * are those checks alone.
 *
 * Each active $from enrolment of a student not in $exceptStudentIds (repeaters, which the caller handles; an id
 * that is not a uuid is ignored) is completed on $from's last day and the student enrolled in the mapped section
 * of $to from $on, or skipped with the reason (PromotionSkip, M12). Returns who was promoted (into which section)
 * and who was skipped (why); running it again promotes nobody. preview() answers the same, by the same rule and
 * refusals, writing nothing, for a screen to confirm with.
 *
 * Racing writes: an EnrolStudent into $to for a student being promoted makes the insert here fail on the
 * one-enrolment-per-year index, and the whole run rolls back, refused with a FieldError on 'promotion' (something
 * changed meanwhile: check again, then run it again). A student
 * marked as left at the same instant may still be promoted (their status is read without a lock, because locking
 * student rows here would deadlock against that save).
 */
final readonly class PromoteYear
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * Typed loosely on purpose: the ids come from a screen, and each is checked before any query.
     *
     * @param  array<array-key, mixed>  $map  from-section id => to-section id
     * @param  array<mixed>  $exceptStudentIds  student ids
     */
    public function handle(AcademicYear $from, AcademicYear $to, array $map, array $exceptStudentIds = [], ?CarbonImmutable $on = null): PromotionResult
    {
        $this->current->require();
        $checked = self::checked($from, $to, $map, $exceptStudentIds, $on);
        $targetClass = $checked['targetClass'];
        $endsOn = $from->ends_on->toDateString();
        $startsOn = $checked['on']->toDateString();

        try {
            return DB::transaction(function () use ($from, $to, $checked, $targetClass, $endsOn, $startsOn): PromotionResult {
                // Share locks: a section voided at the same moment is either seen here or waits for this run.
                if (Section::query()->whereIn('id', array_keys($targetClass))->sharedLock()->get()->contains(fn (Section $section): bool => $section->status !== SectionStatus::Active)) {
                    throw new FieldError('map', 'people.promotion.section_void');
                }

                $plan = self::plan($from, $to, $checked['map'], $checked['except'], lock: true);

                foreach ($plan['moves'] as $move) {
                    $enrolment = $move->enrolment;
                    $placement = $move->placement;
                    $enrolment->fill(['status' => EnrolmentStatus::Completed, 'left_on' => $endsOn])->save();

                    if ($placement->ends_on === null || $placement->ends_on->toDateString() !== $endsOn) {
                        $placement->fill(['ends_on' => $endsOn])->save();
                    }

                    // A completed enrolment keeps no open placement. One that is still open starts after the year's
                    // last day (the one covering that day was just ended), so it ends on its own first day.
                    foreach (EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->get() as $stray) {
                        $stray->fill(['ends_on' => max($endsOn, $stray->starts_on->toDateString())])->save();
                    }

                    $next = Enrolment::query()->create([
                        'student_id' => $enrolment->student_id,
                        'academic_year_id' => $to->id,
                        'class_id' => $targetClass[$move->toSectionId],
                        'status' => EnrolmentStatus::Active,
                        'joined_on' => $startsOn,
                    ]);

                    EnrolmentPlacement::query()->create([
                        'enrolment_id' => $next->id,
                        'section_id' => $move->toSectionId,
                        'starts_on' => $startsOn,
                    ]);
                }

                return PromotionResult::of($plan['moves'], $plan['skipped']);
            });
        } catch (UniqueConstraintViolationException) {
            // Another save enrolled a student of this run into $to meanwhile; nothing was kept.
            throw new FieldError('promotion', 'people.promotion.changed_meanwhile');
        }
    }

    /**
     * What handle() would do now, by the same rule and with the same refusals, writing nothing (and taking no
     * locks: the run decides again under its own).
     *
     * @param  array<array-key, mixed>  $map  from-section id => to-section id
     * @param  array<mixed>  $exceptStudentIds  student ids
     */
    public function preview(AcademicYear $from, AcademicYear $to, array $map, array $exceptStudentIds = [], ?CarbonImmutable $on = null): PromotionResult
    {
        $this->current->require();
        $checked = self::checked($from, $to, $map, $exceptStudentIds, $on);
        $plan = self::plan($from, $to, $checked['map'], $checked['except'], lock: false);

        return PromotionResult::of($plan['moves'], $plan['skipped']);
    }

    /** The two years, checked as the promotion checks them: $to starts after $from ends and is not closed (FieldError 'to'). */
    public static function checkYears(AcademicYear $from, AcademicYear $to): void
    {
        if ($to->starts_on->toDateString() <= $from->ends_on->toDateString()) {
            throw new FieldError('to', 'people.promotion.to_not_later');
        }

        if ($to->status === AcademicYearStatus::Closed) {
            throw new FieldError('to', 'people.promotion.to_closed');
        }
    }

    /** The day the students join $to, checked as the promotion checks it: within $to (FieldError 'on'). */
    public static function checkJoinDay(AcademicYear $to, CarbonImmutable $on): void
    {
        if (! $to->contains($on)) {
            throw new FieldError('on', 'people.promotion.date_outside_year');
        }
    }

    /**
     * Every input checked, before any write: the map, its sections' years, the years and the day.
     *
     * @param  array<array-key, mixed>  $map
     * @param  array<mixed>  $exceptStudentIds
     * @return array{map: array<string, string>, targetClass: array<string, string>, except: list<string>, on: CarbonImmutable}
     */
    private static function checked(AcademicYear $from, AcademicYear $to, array $map, array $exceptStudentIds, ?CarbonImmutable $on): array
    {
        $map = self::validMap($from, $to, $map);
        $targetClass = self::targetClasses($from, $to, $map);
        $on ??= CarbonImmutable::parse($to->starts_on->toDateString());
        self::checkYears($from, $to);
        self::checkJoinDay($to, $on);
        // An excepted id that is not a uuid cannot be a student; it is ignored, as an unknown one is.
        $except = array_values(array_filter($exceptStudentIds, fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));

        return ['map' => $map, 'targetClass' => $targetClass, 'except' => $except, 'on' => $on];
    }

    /**
     * The one rule, for the run and its preview.
     *
     * @param  array<string, string>  $map
     * @param  list<string>  $except
     * @return array{moves: list<PromotionMove>, skipped: array<string, PromotionSkip>}
     */
    private static function plan(AcademicYear $from, AcademicYear $to, array $map, array $except, bool $lock): array
    {
        $endsOn = $from->ends_on->toDateString();

        $query = Enrolment::query()
            ->where('academic_year_id', $from->id)
            ->where('status', EnrolmentStatus::Active)
            ->whereNotIn('student_id', $except)
            ->orderBy('id');
        $enrolments = ($lock ? $query->lockForUpdate() : $query)->get();
        $studentIds = $enrolments->pluck('student_id')->all();

        $alreadyInTo = Enrolment::query()->where('academic_year_id', $to->id)->where('status', '!=', EnrolmentStatus::Void)->whereIn('student_id', $studentIds)->pluck('student_id')->flip();
        $notActive = Student::query()->whereIn('id', $studentIds)->where('status', '!=', StudentStatus::Active)->pluck('id')->flip();
        // At most one placement covers a day (no overlaps), so one per enrolment.
        $placements = EnrolmentPlacement::query()->whereIn('enrolment_id', $enrolments->modelKeys())->coveringDate($endsOn)->get()->keyBy('enrolment_id');

        $moves = [];
        $skipped = [];

        foreach ($enrolments as $enrolment) {
            $placement = $placements->get($enrolment->id);
            $target = $placement === null ? null : ($map[$placement->section_id] ?? null);

            $reason = match (true) {
                $notActive->has($enrolment->student_id) => PromotionSkip::NotActive,
                $enrolment->leaving_on !== null => PromotionSkip::Leaving,
                $alreadyInTo->has($enrolment->student_id) => PromotionSkip::AlreadyEnrolled,
                $placement === null => PromotionSkip::NotPlaced,
                $target === null => PromotionSkip::Unmapped,
                default => null,
            };

            if ($reason !== null) {
                $skipped[$enrolment->student_id] = $reason;

                continue;
            }

            $moves[] = new PromotionMove($enrolment, $placement, $target);
        }

        return ['moves' => $moves, 'skipped' => $skipped];
    }

    /**
     * The map with every key and value checked to be a uuid string, before any query, so a malformed id is refused
     * like an unknown one (no database error).
     *
     * @param  array<array-key, mixed>  $map
     * @return array<string, string>
     */
    private static function validMap(AcademicYear $from, AcademicYear $to, array $map): array
    {
        $invalid = new FieldError('map', 'people.promotion.map_invalid');

        if ($from->id === $to->id || $map === []) {
            throw $invalid;
        }

        $valid = [];
        foreach ($map as $key => $value) {
            if (! is_string($key) || ! Str::isUuid($key) || ! is_string($value) || ! Str::isUuid($value)) {
                throw $invalid;
            }

            $valid[$key] = $value;
        }

        return $valid;
    }

    /**
     * The class of each target section, after checking the map belongs to the two years.
     *
     * @param  array<string, string>  $map
     * @return array<string, string> to-section id => class id
     */
    private static function targetClasses(AcademicYear $from, AcademicYear $to, array $map): array
    {
        $invalid = new FieldError('map', 'people.promotion.map_invalid');
        $keys = array_keys($map);
        $values = array_values(array_unique($map));

        if (Section::query()->where('academic_year_id', $from->id)->whereIn('id', $keys)->count() !== count($keys)) {
            throw $invalid;
        }

        $classes = [];
        foreach (Section::query()->where('academic_year_id', $to->id)->whereIn('id', $values)->get() as $section) {
            if ($section->status !== SectionStatus::Active) {
                throw new FieldError('map', 'people.promotion.section_void');
            }

            $classes[$section->id] = $section->class_id;
        }

        return count($classes) === count($values) ? $classes : throw $invalid;
    }
}
