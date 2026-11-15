<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\ModuleReadiness;

/** The ledger's readiness (`switch.readiness`): it is not switched on until Books setup is complete. */
final readonly class BooksReady implements ModuleReadiness
{
    public function __construct(private BooksSetup $books) {}

    public function refusal(): ?FieldError
    {
        return $this->books->isComplete() ? null : new FieldError('module', 'ledger.books.not_set_up');
    }
}
