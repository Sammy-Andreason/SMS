<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

/**
 * When a module's nav entry shows, beyond its permission (manifest nav `shownWhen`): asked in the current school, only
 * for a user the entry's permission already allows.
 */
interface NavCondition
{
    public function shows(): bool;
}
