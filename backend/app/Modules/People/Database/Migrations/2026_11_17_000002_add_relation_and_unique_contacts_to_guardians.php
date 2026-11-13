<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How the guardian is related to their children (free text: mother, uncle, ...), and one guardian per phone
     * and per email within a school, so siblings share their guardian's record (SaveGuardian reuses it).
     * Applying this to a table that already holds two guardians of one school with the same phone or email
     * fails; merge those first.
     */
    public function up(): void
    {
        Schema::table('guardians', function (Blueprint $table) {
            $table->text('relation')->nullable();
            $table->uniqueWhere('guardians_school_id_phone_unique', ['school_id', 'phone'], 'phone is not null');
            $table->uniqueWhere('guardians_school_id_email_unique', ['school_id', 'email'], 'email is not null');
        });
    }

    public function down(): void
    {
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropIndex('guardians_school_id_phone_unique');
            $table->dropIndex('guardians_school_id_email_unique');
            $table->dropColumn('relation');
        });
    }
};
