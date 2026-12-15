<?php

declare(strict_types=1);

use App\Modules\People\EmploymentType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A staff member's profile (Stage 2 part 2, P2): the CID, encrypted with an HMAC blind index unique within the
     * school when set (as a student's, ARCHITECTURE 3.10, T5); the employment type (optional, T6); the contract and
     * probation end dates; and the qualifications as free text.
     */
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->text('cid_encrypted')->nullable();
            $table->text('cid_hash')->nullable();
            $table->enum_check('employment_type', EmploymentType::class)->nullable();
            $table->date('contract_ends_on')->nullable();
            $table->date('probation_ends_on')->nullable();
            $table->text('qualifications')->nullable();
            $table->uniqueWhere('staff_school_id_cid_hash_unique', ['school_id', 'cid_hash'], 'cid_hash is not null');
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropIndex('staff_school_id_cid_hash_unique');
            $table->dropColumn(['cid_encrypted', 'cid_hash', 'employment_type', 'contract_ends_on', 'probation_ends_on', 'qualifications']);
        });
    }
};
