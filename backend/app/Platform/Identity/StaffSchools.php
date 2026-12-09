<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Owner\SupportGrantsActive;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Eloquent\Collection;

/**
 * The schools whose staff web a user may open, for the redirect after sign-in, the school chooser and the shell's
 * "Switch school" (hasOtherThan). For staff: the active schools of their staff bindings where SchoolAccess,
 * resolved inside each, still gives a staff role (so an archived record or a stale binding does not count). For a
 * platform owner: the active schools with an active support grant (SupportGrantsActive), which is exactly where
 * SchoolAccess gives them Support. Must run outside any transaction (it switches school).
 */
final readonly class StaffSchools
{
    public function __construct(
        private ContactDirectory $directory,
        private CurrentSchool $current,
        private SchoolAccess $access,
        private SupportGrantsActive $grants,
    ) {}

    /** @return list<School> by name */
    public function for(User $user): array
    {
        if ($user->is_platform_owner) {
            return array_values($this->candidates($user)->all());
        }

        return array_values(array_filter($this->candidates($user)->all(), fn (School $school): bool => $this->isStaffIn($user, $school)));
    }

    /**
     * Where a user goes once signed in (OtpLogin, LocalSignIn): a platform owner to the owner area; to $preferredSlug's
     * school if they are staff there (a school's own login page); otherwise to their one staff school, the chooser for
     * several, or the not-linked page.
     */
    public function landingFor(User $user, ?string $preferredSlug = null): string
    {
        if ($user->is_platform_owner) {
            return url('/owner');
        }

        $schools = $this->for($user);

        foreach ($schools as $school) {
            if ($school->slug === $preferredSlug) {
                return route('school.home', ['school' => $school]);
            }
        }

        return match (count($schools)) {
            0 => route('not-linked'),
            1 => route('school.home', ['school' => $schools[0]]),
            default => route('schools'),
        };
    }

    /** Whether the user may open the staff web of a school other than $school: stops at the first one found. */
    public function hasOtherThan(User $user, School $school): bool
    {
        if ($user->is_platform_owner) {
            return $this->candidates($user, except: $school)->isNotEmpty();
        }

        foreach ($this->candidates($user, except: $school) as $other) {
            if ($this->isStaffIn($user, $other)) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, School> the active schools of the user's staff bindings, or an owner's granted ones, by name */
    private function candidates(User $user, ?School $except = null): Collection
    {
        $ids = $user->is_platform_owner
            ? array_keys($this->grants->all())
            : array_column(array_filter($this->directory->schoolsFor($user), fn (array $binding): bool => $binding['kind'] === SubjectKind::Staff), 'school_id');
        $ids = array_values(array_diff(array_unique($ids), [$except?->id]));

        if ($ids === []) {
            return new Collection;
        }

        return School::query()->whereIn('id', $ids)->where('is_active', true)->orderBy('name')->orderBy('id')->get();
    }

    private function isStaffIn(User $user, School $school): bool
    {
        return $this->current->run($school, fn (School $school): bool => $this->access->resolve($user, $school)->isStaff());
    }
}
