<?php

declare(strict_types=1);

use App\Platform\Identity\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Master. Whom to call about a student in an emergency (the admission form's section F). Written only by
     * SaveEmergencyContacts, which replaces the student's set (rows it drops are deleted and audited, like a
     * config join sync; ARCHITECTURE 3.4).
     *
     * Not a sign-in contact: no identity lookup reads this table, so it has no definer_lookup policy and no
     * contact index (ARCHITECTURE 3.15). The phone is stored normalised, as staff, guardian and student phones are.
     */
    public function up(): void
    {
        Schema::create('student_emergency_contacts', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->text('name');
            $table->text('relationship')->nullable();
            $table->text('phone');
            $table->checkConstraint('phone_e164', "phone ~ '".Phone::STORED_PATTERN."'");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_emergency_contacts');
    }
};
