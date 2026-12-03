<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Documents\StatementPdf;
use App\Modules\Fees\FeesPermission;
use App\Modules\People\Models\Student;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * A student's fee statement printed as a PDF (design 7.1, 8.2: every export is audited; C12): the bytes, rendered in
 * the request (one student's rows: a small document), and `fees.statement.printed` (subject the student, the period)
 * in the audit log. For whoever may see fee status (fees.status.view; support too, read only: it writes no money).
 */
final readonly class PrintStatement
{
    public const string AUDIT = 'fees.statement.printed';

    public function __construct(private CurrentSchool $current, private StatementPdf $pdf, private AuditWriter $audit) {}

    public function handle(Student $student, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): string
    {
        $this->current->require();
        AccessContext::require(FeesPermission::STATUS_VIEW);
        $bytes = $this->pdf->render($student, $from, $to);
        $this->audit->record(self::AUDIT, $student, after: ['from' => $from?->toDateString(), 'to' => $to?->toDateString()]);

        return $bytes;
    }
}
