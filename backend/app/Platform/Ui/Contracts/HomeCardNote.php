<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

use App\Platform\Authorization\AccessContext;

/**
 * A HomeCard that may say something in words instead of its counts (browser test I3: "Staff today" on a day that is
 * not a school day). While note() answers, the card shows that and no item; while it is null, the card is as before.
 */
interface HomeCardNote
{
    /** What the card says instead of its counts for $access, translated; null to show its counts. */
    public function note(AccessContext $access): ?string;
}
