<?php

declare(strict_types=1);

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's fee heads (design 3.2): each with one income account and one concession account of the school's
     * chart (ARCHITECTURE decision 9), checked postable income by SaveFeeHead. Archived, never deleted. A system head
     * (`opening_balance`) has a system key, once per school.
     */
    public function up(): void
    {
        Schema::create('fee_heads', function (Blueprint $table) {
            $table->tenant();
            $table->text('code');
            $table->text('name');
            $table->text('system_key')->nullable();
            $table->enum_check('basis', FeeBasis::class);
            $table->enum_check('applies_to', FeeAppliesTo::class);
            $table->tenantForeign('income_account_id', 'ledger_accounts');
            $table->tenantForeign('concession_account_id', 'ledger_accounts');
            $table->integer('position');
            $table->timestampTz('archived_at')->nullable();

            $table->unique(['school_id', 'code']);
            $table->uniqueWhere('fee_heads_school_id_system_key_unique', ['school_id', 'system_key'], 'system_key is not null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_heads');
    }
};
