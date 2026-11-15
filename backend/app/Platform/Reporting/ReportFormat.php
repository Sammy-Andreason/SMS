<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

/** What a report is exported as: an Excel workbook (ExcelWriter) or a PDF (PdfRenderer). */
enum ReportFormat: string
{
    case Xlsx = 'xlsx';
    case Pdf = 'pdf';

    public function mime(): string
    {
        return match ($this) {
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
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

    public function extension(): string
    {
        return $this->value;
    }
}
