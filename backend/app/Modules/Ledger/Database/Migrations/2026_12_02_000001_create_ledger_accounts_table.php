<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PartyKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's chart of accounts (ARCHITECTURE 4.1 with amendment A1), copied from the standard template by
     * ApplyChartTemplate and then the school's own. A group is not postable. An account is archived, never deleted.
     */
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->tenant();
            $table->text('code');
            $table->text('name');
            $table->enum_check('type', AccountType::class);
            $table->tenantForeign('parent_id', 'ledger_accounts', nullable: true);
            $table->boolean('is_postable');
            $table->boolean('is_control')->default(false);
            $table->enum_check('party_kind', PartyKind::class)->nullable();
            $table->text('system_key')->nullable();
            $table->enum_check('money_kind', MoneyKind::class)->nullable();
            $table->enum_check('cash_flow_activity', CashFlowActivity::class)->nullable();
            $table->timestampTz('archived_at')->nullable();

            $table->unique(['school_id', 'code']);
            $table->uniqueWhere('ledger_accounts_school_id_system_key_unique', ['school_id', 'system_key'], 'system_key is not null');
            // A money account is a postable asset (amendment A1); a party is carried only by a control account.
            $table->checkConstraint('money_kind_on_postable_asset', "money_kind is null or (type = 'asset' and is_postable)");
            $table->checkConstraint('party_kind_on_control', 'party_kind is null or is_control');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounts');
    }
};
