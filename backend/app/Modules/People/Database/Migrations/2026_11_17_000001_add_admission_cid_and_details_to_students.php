<?php

declare(strict_types=1);

use App\Modules\People\Gender;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's admission number (required, unique within the school), date of birth, gender, and the CID:
     * encrypted, with an HMAC blind index unique within the school when set (ARCHITECTURE 3.10).
     *
     * Rows that already exist get a unique placeholder admission number ("PENDING-" and a uuid, evaluated per
     * row), so the NOT NULL column and its unique index can be added to a populated table; the school replaces
     * the placeholder. The default is then dropped: new rows must give a real one.
     */
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->text('admission_no')->default(new Expression("('PENDING-' || gen_random_uuid()::text)"));
            $table->date('date_of_birth')->nullable();
            $table->enum_check('gender', Gender::class)->nullable();
            $table->text('cid_encrypted')->nullable();
            $table->text('cid_hash')->nullable();
            $table->unique(['school_id', 'admission_no']);
            $table->uniqueWhere('students_school_id_cid_hash_unique', ['school_id', 'cid_hash'], 'cid_hash is not null');
        });

        Schema::table('students', function (Blueprint $table) {
            $table->text('admission_no')->change();
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex('students_school_id_cid_hash_unique');
            $table->dropUnique(['school_id', 'admission_no']);
            $table->dropColumn(['admission_no', 'date_of_birth', 'gender', 'cid_encrypted', 'cid_hash']);
        });
    }
};
