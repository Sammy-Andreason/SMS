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
    /** The header row, in order. */
    public const array COLUMNS = [
        'admission_no', 'first_name', 'last_name', 'date_of_birth', 'gender', 'cid', 'class', 'section',
        'guardian1_name', 'guardian1_relation', 'guardian1_email', 'guardian1_phone',
        'guardian2_name', 'guardian2_relation', 'guardian2_email', 'guardian2_phone',
    ];

    /**
     * The columns a row must fill in. The brief names admission_no, first_name, class, section and guardian1_name;
     * last_name is SaveStudent's (a student needs one), and guardian1_relation is the first guardian's slot
     * (father, mother or guardian), without which SaveStudentGuardians cannot place them.
     */
    public const array REQUIRED = ['admission_no', 'first_name', 'last_name', 'class', 'section', 'guardian1_name', 'guardian1_relation'];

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
