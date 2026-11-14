<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A guardian's occupation and work address, and their CID or passport number (owner decision O22): free text,
     * encrypted, with the blind index cid_hash unique within the school when set, so SaveGuardian can reuse a
     * parent across siblings by CID as it does by phone and email (ARCHITECTURE 3.10, 3.15).
     */
    public function up(): void
    {
        Schema::table('guardians', function (Blueprint $table) {
            $table->text('occupation')->nullable();
            $table->text('work_address')->nullable();
            $table->text('cid_encrypted')->nullable();
            $table->text('cid_hash')->nullable();
            $table->uniqueWhere('guardians_school_id_cid_hash_unique', ['school_id', 'cid_hash'], 'cid_hash is not null');
        });
    }

    public function down(): void
    {
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropIndex('guardians_school_id_cid_hash_unique');
            $table->dropColumn(['occupation', 'work_address', 'cid_encrypted', 'cid_hash']);
        });
    }
};
