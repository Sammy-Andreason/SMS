<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\People\Models\Staff;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Who decided a leave request, as the staff member and the deciders read it (review Minor 8, T224): the name on the
 * decider's staff record in this school, read through their live sign-in binding; "The office" when no record of theirs
 * holds here (support, or a record archived since). Never the account's display name, which may be the phone number or
 * email it was first made from. Scoped (LeaveServiceProvider): each decider is looked up once a request or job.
 */
final class DeciderNames
{
    /** @var array<string, string|null> by school and user id */
    private array $names = [];

    public function __construct(private readonly IdentityBinder $binder, private readonly CurrentSchool $current) {}

    /** $decider's name ("The office" when no staff record of theirs holds here), or null when nobody has decided. */
    public function of(?User $decider): ?string
    {
        if ($decider === null) {
            return null;
        }

        return $this->staffName($decider) ?? (string) __('leave.decided_by_office'); // @pest-mutate-ignore: RemoveStringCast
    }

    /** The name on $user's staff record in this school, or null when none of theirs holds here. */
    public function staffName(User $user): ?string
    {
        $key = $this->current->require()->id.'|'.$user->id;
        if (! array_key_exists($key, $this->names)) {
            $this->names[$key] = $this->lookUp($user);
        }

        return $this->names[$key];
    }

    private function lookUp(User $user): ?string
    {
        foreach ($this->binder->liveBindings($user) as $binding) {
            if ($binding['kind'] === SubjectKind::Staff) {
                return Staff::query()->findOrFail($binding['subject_id'])->name;
            }
        }

        return null;
    }
}
