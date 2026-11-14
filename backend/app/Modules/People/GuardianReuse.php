<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * What SaveStudentGuardians does when a slot's contacts or CID belong to a guardian the school already has (owner
 * decision O8). Ask: refuse with GuardianReuseToConfirm until the caller names that guardian as confirmed (the
 * add-student and edit screens). Accept: link that guardian straight away (the import, which cannot ask per row).
 * Either way one person never fills two slots of a student.
 */
enum GuardianReuse
{
    case Ask;
    case Accept;
}
