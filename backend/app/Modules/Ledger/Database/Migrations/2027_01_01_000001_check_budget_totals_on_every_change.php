<?php

declare(strict_types=1);

use App\Modules\Ledger\Queries\Schema\BudgetTriggers;
use Illuminate\Database\Migrations\Migration;

/*
 * A budget's total is its lines' sum on every change, not only when a line is inserted (G3 review I-1): a draft's
 * lines are rewritten and its total moves with them, so linesSumTo()'s insert-only check is replaced, for budgets
 * only and under the same name, by one that runs on every write to a budget or its lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        BudgetTriggers::linesAddUpOnEveryChange();
    }

    public function down(): void
    {
        BudgetTriggers::linesAddUpOnInsertOnly();
    }
};
