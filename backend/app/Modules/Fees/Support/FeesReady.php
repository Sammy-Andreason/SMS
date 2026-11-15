<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\ModuleReadiness;

/**
 * Fees' readiness (`switch.readiness`), whoever switches them on: not until the ledger's Books setup is complete
 * (plan note N1), and not until the start page has set the fees start month and copied the template in, so fees are
 * only ever switched on the first time through that page.
 */
final readonly class FeesReady implements ModuleReadiness
{
    public function __construct(private FeesStartState $start) {}

    public function refusal(): ?FieldError
    {
        return match (true) {
            $this->start->switchOverDate() === null => new FieldError('module', 'fees.start.books_not_set_up'),
            $this->start->startMonth() === null => new FieldError('module', 'fees.start.not_started'),
            default => null,
        };
    }
}
