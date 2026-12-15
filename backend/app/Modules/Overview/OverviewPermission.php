<?php

declare(strict_types=1);

namespace App\Modules\Overview;

/** The Overview permissions (module.php registers them and their default grants, Stage 2 part 3). */
final class OverviewPermission
{
    /** The principal's today in the app: roll calls, staff and what waits for a decision. */
    public const string TODAY_VIEW = 'overview.today.view';

    /** Reminding a section's roll-call taker that today's roll call is not taken yet. */
    public const string ROLL_CALL_REMIND = 'overview.roll_call.remind';
}
