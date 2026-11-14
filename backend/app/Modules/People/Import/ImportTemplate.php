<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The student import's template (Task 16): its columns, and the .xlsx with just the header row. */
final class ImportTemplate
{
    /** The student's own columns: SaveStudent's field names. */
    public const array STUDENT = [
        'admission_no', 'first_name', 'last_name', 'date_of_birth', 'gender', 'cid', 'nationality', 'emis_code',
        'passport_no', 'previous_school', 'previous_grade',
        'present_village', 'present_gewog', 'present_dzongkhag', 'permanent_village', 'permanent_gewog', 'permanent_dzongkhag',
        'application_date', 'application_no',
    ];

    /** Each guardian slot's fields (SaveGuardian's, plus the link's relationship); a column is `{slot}_{field}`. */
    public const array GUARDIAN_FIELDS = ['name', 'relationship', 'cid', 'occupation', 'phone', 'email'];

    /** The one emergency contact (SaveEmergencyContacts' fields); a column is `emergency_{field}`. */
    public const array EMERGENCY_FIELDS = ['name', 'relationship', 'phone'];

    /**
     * The header row, in order (the brief as amended 2026-11-14, O20 to O23): the student, the class and section of
     * the current year, one emergency contact, then the Father, Mother and Guardian slots. The questionnaire is
     * not imported.
     */
    public const array COLUMNS = [
        ...self::STUDENT, 'class', 'section',
        'emergency_name', 'emergency_relationship', 'emergency_phone',
        'father_name', 'father_relationship', 'father_cid', 'father_occupation', 'father_phone', 'father_email',
        'mother_name', 'mother_relationship', 'mother_cid', 'mother_occupation', 'mother_phone', 'mother_email',
        'guardian_name', 'guardian_relationship', 'guardian_cid', 'guardian_occupation', 'guardian_phone', 'guardian_email',
    ];

    /**
     * The columns every row fills in (last_name is SaveStudent's). A row also needs at least one guardian with a
     * name and a phone or email (StudentRowValidator).
     */
    public const array REQUIRED = ['admission_no', 'first_name', 'last_name', 'class', 'section'];

    public const string FILENAME = 'student-import-template.xlsx';

    public static function download(): StreamedResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'student-import-template-');
        $path = is_string($path) ? $path : throw new \RuntimeException('Could not create a temporary file for the template.');

        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValuesWithStyle(self::COLUMNS, (new Style)->withFontBold(true)));
            $writer->close();
            $bytes = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, self::FILENAME, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
