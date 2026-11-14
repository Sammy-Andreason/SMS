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
 * The schools whose staff web a user may open: active schools where SchoolAccess, resolved inside each school,
 * gives them a staff role (or support). The candidates come from the user's bindings (ContactDirectory, which
 * reads raw school_logins) and, for a platform owner, the active support grants (SupportGrantsActive); the decision is SchoolAccess's, so an archived staff record or a stale binding does
 * not count. Used for the redirect after sign-in, the school chooser and the shell's "Switch school"
 * (hasOtherThan). Must run outside any transaction (it switches school).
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
        return array_values(array_filter($this->candidates($user)->all(), fn (School $school): bool => $this->isStaffIn($user, $school)));
    }

    /** Whether the user may open the staff web of a school other than $school: stops at the first one found. */
    public function hasOtherThan(User $user, School $school): bool
    {
        foreach ($this->candidates($user, except: $school) as $other) {
            if ($this->isStaffIn($user, $other)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Staff bindings for everyone else; for a platform owner, the schools with an active support grant only (SchoolAccess
     * gives an owner nothing from bindings, so they are not asked for). Either way SchoolAccess decides, school by school.
     *
     * @return Collection<int, School> the active schools the user has a staff binding or a support grant in, by name
     */
    private function candidates(User $user, ?School $except = null): Collection
    {
        $ids = [];

        if ($user->is_platform_owner) {
            foreach (array_keys($this->grants->all()) as $schoolId) {
                $ids[$schoolId] = true;
            }
        } else {
            foreach ($this->directory->schoolsFor($user) as $binding) {
                if ($binding['kind'] === SubjectKind::Staff) {
                    $ids[$binding['school_id']] = true;
                }
            }
        }

        if ($except !== null) {
            unset($ids[$except->id]);
        }

        if ($ids === []) {
            return new Collection;
        }

        return School::query()->whereIn('id', array_keys($ids))->where('is_active', true)->orderBy('name')->orderBy('id')->get();
    }

    private function isStaffIn(User $user, School $school): bool
    {
        return $this->current->run($school, fn (School $school): bool => $this->access->resolve($user, $school)->isStaff());
    }
}
