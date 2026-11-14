<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Master. A student's answers to one questionnaire definition (App\Modules\People\Questionnaires), one row per
     * student and definition, written by SaveQuestionnaire (ARCHITECTURE 3.15, owner decisions O20 and O21).
     *
     * answers holds the partnership and child-profile sections as JSON. health_answers holds the health and
     * support sections, the admission form's allergies among them, as encrypted JSON (Laravel's encrypted cast):
     * read only through HealthAccess, never logged.
     */
    public function up(): void
    {
        Schema::create('student_questionnaires', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->text('definition');
            $table->jsonb('answers')->default('{}');
            $table->text('health_answers')->nullable();
            $table->date('completed_on')->nullable();
            $table->text('acknowledged_by')->nullable();
            $table->date('acknowledged_on')->nullable();
            $table->unique(['school_id', 'student_id', 'definition']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_questionnaires');
    }
};
