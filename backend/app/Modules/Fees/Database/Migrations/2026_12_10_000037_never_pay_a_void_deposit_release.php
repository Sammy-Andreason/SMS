<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\Schema\DepositTriggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * A release of a security deposit voided before it was ever paid is never marked paid afterwards (B2.5 review F2a):
     * the paid columns cannot be written on a row already void (DepositTriggers::createPaidAfterVoidCheck()).
     */
    public function up(): void
    {
        DepositTriggers::createPaidAfterVoidCheck();
    }

    public function down(): void
    {
        DepositTriggers::dropPaidAfterVoidCheck();
    }
};
