<?php

declare(strict_types=1);

use App\Platform\Identity\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's suppliers (design 3.9): a name unique in the school, contact and bank details, an optional default
     * expense account of the school's chart (checked postable expense by SaveSupplier), and payment terms of 0 to 365
     * days. The bank account number is stored encrypted (the model's `encrypted` cast), so it is `text`. Email and
     * phone are stored normalised and CHECKed as People's contacts are, without the identity lookups' indexes (a
     * supplier is never a login). Archived, never deleted.
     */
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->text('tax_no')->nullable();
            $table->text('phone')->nullable();
            $table->text('email')->nullable();
            $table->text('bank_name')->nullable();
            $table->text('bank_account_no')->nullable();
            $table->tenantForeign('default_expense_account_id', 'ledger_accounts', nullable: true);
            $table->integer('payment_terms_days')->default(0);
            $table->timestampTz('archived_at')->nullable();

            $table->unique(['school_id', 'name']);
            $table->checkConstraint('payment_terms_days_range', 'payment_terms_days between 0 and 365');
            // As People's contacts() CHECKs them: no whitespace, a lowercase email, an E.164 Bhutan mobile.
            $table->checkConstraint('email_normalised', "email is null or (email = lower(email) and email !~ '\\s')");
            $table->checkConstraint('phone_e164', "phone is null or phone ~ '".Phone::STORED_PATTERN."'");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
