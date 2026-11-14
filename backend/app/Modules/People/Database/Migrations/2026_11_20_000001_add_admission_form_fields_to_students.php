<?php

declare(strict_types=1);

use App\Modules\People\Dzongkhag;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The core fields of the admission form (ARCHITECTURE 3.15, owner decisions O20 and O23), all optional: the
     * passport number (encrypted, no index), the EMIS code and the application number (each unique within the
     * school when set), the office's application date and remarks, and a present and a permanent address whose
     * dzongkhag is one of the 20. has_allergy_note says the health answers hold an allergy, so a list can show the
     * badge without decrypting them; SaveQuestionnaire keeps it in line.
     */
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->text('nationality')->nullable();
            $table->text('passport_no')->nullable();
            $table->text('emis_code')->nullable();
            $table->text('religion')->nullable();
            $table->text('home_language')->nullable();
            $table->text('previous_school')->nullable();
            $table->text('previous_grade')->nullable();
            $table->date('application_date')->nullable();
            $table->text('application_no')->nullable();
            $table->text('office_remarks')->nullable();
            $table->text('present_village')->nullable();
            $table->text('present_gewog')->nullable();
            $table->enum_check('present_dzongkhag', Dzongkhag::class)->nullable();
            $table->text('permanent_village')->nullable();
            $table->text('permanent_gewog')->nullable();
            $table->enum_check('permanent_dzongkhag', Dzongkhag::class)->nullable();
            $table->boolean('has_allergy_note')->default(false);
            $table->uniqueWhere('students_school_id_emis_code_unique', ['school_id', 'emis_code'], 'emis_code is not null');
            $table->uniqueWhere('students_school_id_application_no_unique', ['school_id', 'application_no'], 'application_no is not null');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex('students_school_id_emis_code_unique');
            $table->dropIndex('students_school_id_application_no_unique');
            $table->dropColumn([
                'nationality', 'passport_no', 'emis_code', 'religion', 'home_language', 'previous_school', 'previous_grade',
                'application_date', 'application_no', 'office_remarks', 'present_village', 'present_gewog',
                'present_dzongkhag', 'permanent_village', 'permanent_gewog', 'permanent_dzongkhag', 'has_allergy_note',
            ]);
        });
    }
};
