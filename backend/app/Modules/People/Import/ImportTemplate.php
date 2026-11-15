<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\GuardianRole;
use App\Platform\Files\XlsxBytes;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The student import's template (Task 16, as amended 2026-11-14, O20 to O23): its columns, and the .xlsx with
 * just the header row. The questionnaire is not imported.
 */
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

    /** The columns every row fills in (last_name is SaveStudent's); a row also needs a reachable guardian. */
    public const array REQUIRED = ['admission_no', 'first_name', 'last_name', 'class', 'section'];

    public const string FILENAME = 'student-import-template.xlsx';

    /** @var list<string>|null */
    private static ?array $columns = null;

    /**
     * The header row, in order: the student, class and section, the emergency contact, then each guardian slot.
     *
     * @return list<string>
     */
    public static function columns(): array
    {
        if (self::$columns === null) {
            $columns = [...self::STUDENT, 'class', 'section'];
            foreach (self::EMERGENCY_FIELDS as $field) {
                $columns[] = "emergency_{$field}";
            }
            foreach (GuardianRole::cases() as $role) {
                foreach (self::GUARDIAN_FIELDS as $field) {
                    $columns[] = "{$role->value}_{$field}";
                }
            }
            self::$columns = $columns;
        }

        return self::$columns;
    }

    public static function download(): StreamedResponse
    {
        $bytes = XlsxBytes::build(function (Writer $writer): void {
            $writer->addRow(Row::fromValuesWithStyle(self::columns(), (new Style)->withFontBold(true)));
        });

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, self::FILENAME, ['Content-Type' => XlsxBytes::MIME]);
    }
}
