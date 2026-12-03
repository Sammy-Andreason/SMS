<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Platform\Http\FieldError;

/**
 * Task 22: the name, phone or email given for a filled slot differs from the guardian in it, and the caller has not
 * said what that is (SlotChange): a correction to the same person (saved on the guardian, whom siblings share) or a
 * different person (the one in the slot taken off, the new one linked). Typing over a slot never turns one person
 * into another unasked. The screen shows the stored guardian's name and asks; its answer names the link it was
 * about ($linkId), so an answer about a slot that has changed since is asked again.
 */
final class GuardianChangeToConfirm extends FieldError
{
    private function __construct(public readonly GuardianRole $role, public readonly string $linkId, public readonly string $guardianName)
    {
        parent::__construct('guardians.'.$role->value.'.name', 'people.guardian.change_unconfirmed');
    }

    public static function of(GuardianRole $role, GuardianStudent $link, Guardian $guardian): self
    {
        return new self($role, $link->id, $guardian->name);
    }
}
