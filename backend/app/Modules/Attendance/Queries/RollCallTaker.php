<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Leave\Contracts\StaffAway;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who takes a section's morning roll call on a day, and answers its child leave (S25, S34, S41). The seam part 2
 * edits: only the body of isAway(). Other modules ask through Contracts\RollCallTakers.
 */
final readonly class RollCallTaker
{
    public function __construct(private SchoolRoles $roles) {}

    /**
     * Who takes $section's morning roll call on $date and answers its child leave: the class facilitator, unless away
     * (or archived, S140); then the principal (the first not-archived built-in principal by name). Null when neither
     * exists.
     */
    public function forSection(Section $section, CarbonImmutable $date): ?string
    {
        $facilitator = $section->class_facilitator_staff_id;
        $active = $facilitator === null ? [] : self::ids(Staff::query()->active()->whereKey($facilitator)->pluck('id')->all());

        return $this->taker($section, $date, $active, $this->principal());
    }

    /**
     * The current-year, not void sections whose roll call $staffId takes on $date, in the classes' order: exactly
     * those forSection() answers $staffId for.
     *
     * @return Collection<int, Section>
     */
    public function sectionsFor(string $staffId, CarbonImmutable $date): Collection
    {
        $sections = Section::query()
            ->currentActive()
            ->inClassOrder()
            ->get();

        $facilitators = $sections->pluck('class_facilitator_staff_id')->filter()->unique()->values()->all();
        $active = $facilitators === [] ? [] : self::ids(Staff::query()->active()->whereIn('id', $facilitators)->pluck('id')->all());
        $principal = $this->principal();

        return $sections->filter(fn (Section $section): bool => $this->taker($section, $date, $active, $principal) === $staffId)
            ->values()
            ->toBase();
    }

    /**
     * Whether $staffId is away on $date, asked of Leave's StaffAway (Stage 2 part 2 D2, T35): approved full-day leave or
     * an office leave mark, unless they are marked present that day. Up to two queries a call (T211).
     */
    private function isAway(string $staffId, CarbonImmutable $date): bool
    {
        return app(StaffAway::class)->isAwayOn($staffId, $date);
    }

    /** @param  list<string>  $activeStaff  the ids of the not-archived staff among the class facilitators */
    private function taker(Section $section, CarbonImmutable $date, array $activeStaff, ?string $principal): ?string
    {
        $facilitator = $section->class_facilitator_staff_id;

        if ($facilitator !== null && in_array($facilitator, $activeStaff, true) && ! $this->isAway($facilitator, $date)) {
            return $facilitator;
        }

        return $principal;
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        // For the type checker: pluck('id') of a uuid key is already a list of strings, so both wrappers are
        // equivalent mutants (Phase D fix wave, T226).
        return array_values(array_filter($ids, is_string(...))); // @pest-mutate-ignore: UnwrapArrayFilter,UnwrapArrayValues
    }

    /** The first not-archived staff member holding the built-in principal role, by name (S41). */
    private function principal(): ?string
    {
        $principal = $this->roles->builtIn(Role::Principal)->id;
        $id = Staff::query()->active()
            ->whereHas('roles', fn (Builder $roles): Builder => $roles->where('role_id', $principal))
            ->orderBy('name')->orderBy('id')
            ->value('id');

        return is_string($id) ? $id : null;
    }
}
