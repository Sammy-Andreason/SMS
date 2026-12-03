<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\Schema\ChargeTriggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * fee_charges_student_matches reads the enrolment plainly, not FOR SHARE: an enrolment's student never changes.
     * (The charge's foreign keys still take the student and the enrolment FOR KEY SHARE at the insert; every charge
     * writer takes the student FOR KEY SHARE first, ruling C5b I7.) Replaces the trigger's function in place.
     */
    public function up(): void
    {
        ChargeTriggers::createStudentMatchesCheck();
    }

    public function down(): void
    {
        // The earlier body held the row FOR SHARE; nothing depends on that, so the plain read stays.
    }
};
