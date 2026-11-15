<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\ModuleReadiness;

/**
 * Fees' readiness (`switch.readiness`): not switched on until the ledger's Books setup is complete (plan note N1),
 * whoever switches it, the accountant's start page or the school admin's module switches.
 */
final readonly class FeesReady implements ModuleReadiness
{
    public function __construct(private BooksSetup $books) {}

    public function refusal(): ?FieldError
    {
        return $this->books->isComplete() ? null : new FieldError('module', 'fees.start.books_not_set_up');
    }
}
