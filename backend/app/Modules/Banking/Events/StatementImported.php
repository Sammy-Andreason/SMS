<?php

declare(strict_types=1);

namespace App\Modules\Banking\Events;

use App\Modules\Banking\Models\BankStatement;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A bank statement was imported (ImportStatement::write(), in the request or in ImportBankStatementJob), dispatched
 * once its transaction commits. The one place the matcher hooks in after an import (F3a: listen for this and match the
 * statement's new lines).
 */
final readonly class StatementImported implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public BankStatement $statement) {}
}
