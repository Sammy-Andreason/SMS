<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Closure;
use Illuminate\Support\Facades\Auth;

/** Signing a demo user in for the Actions, as the console does it: no session, the user's access in the school bound. */
trait ActsAs
{
    /**
     * $work run with $user signed in for the Actions in $school (no session: the console), then nobody signed in.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function as(School $school, User $user, Closure $work): mixed
    {
        $this->actAs($school, $user);
        try {
            return $work();
        } finally {
            app()->forgetInstance(AccessContext::class);
            Auth::guard('web')->forgetUser();
        }
    }

    /** Signs $user in for the Actions, with their access in $school bound. */
    private function actAs(School $school, User $user): void
    {
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, app(SchoolAccess::class)->resolve($user, $school));
    }
}
