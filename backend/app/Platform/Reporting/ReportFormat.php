<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Files\XlsxBytes;

/** What a report is exported as: an Excel workbook (ExcelWriter) or a PDF (PdfRenderer). The value is the extension. */
enum ReportFormat: string
{
    case Xlsx = 'xlsx';
    case Pdf = 'pdf';

    public function mime(): string
    {
        return match ($this) {
            self::Xlsx => XlsxBytes::MIME,
            self::Pdf => 'application/pdf',
        };
    }

    /** The Export button's label. */
    public function label(): string
    {
        return match ($this) {
            self::Xlsx => __('ui.export.xlsx'),
            self::Pdf => __('ui.export.pdf'),
        };
    }
}
