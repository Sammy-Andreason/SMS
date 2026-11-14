<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Modules\People\Models\Guardian;
use App\Platform\Http\FieldError;

/**
 * Owner decision O8: the contacts or CID given for a guardian's slot belong to a guardian this school already has
 * (a sibling's parent), and the user has not agreed to link that same person. The screen shows the guardian's
 * name and asks; agreeing passes the guardian's id back as confirmed. Only this school's guardians are ever
 * matched (SaveGuardian), so nothing is said about another school.
 */
final class GuardianReuseToConfirm extends FieldError
{
    private function __construct(public readonly GuardianRole $role, public readonly string $guardianId, public readonly string $guardianName)
    {
        parent::__construct('guardians.'.$role->value.'.name', 'people.guardian.reuse_unconfirmed');
    }

    public static function of(GuardianRole $role, Guardian $guardian): self
    {
        return new self($role, $guardian->id, $guardian->name);
    }
}
