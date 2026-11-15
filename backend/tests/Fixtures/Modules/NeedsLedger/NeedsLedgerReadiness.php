<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\NeedsLedger;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\ModuleReadiness;

/** Not ready until the school's Books setup is complete (as FeesReady will be). */
final readonly class NeedsLedgerReadiness implements ModuleReadiness
{
    public function __construct(private BooksSetup $books) {}

    public function refusal(): ?FieldError
    {
        return $this->books->isComplete() ? null : new FieldError('module', 'ledger.books.not_set_up');
    }
}
