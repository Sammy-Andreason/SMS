<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Contracts;

use App\Platform\Authorization\AccessContext;

/**
 * A report whose PDF is not one table (plan M14, G5: the month-end pack, several reports in one PDF): ReportOutput asks
 * it for the whole PDF instead of drawing its rows. $access is the requester's (the signed-in user's in a request, the
 * requester's resolved afresh in a queued run, where nobody is signed in), so what the PDF holds can follow what they
 * may see. Its Excel is still its rows.
 */
interface RendersOwnPdf extends Report
{
    /**
     * The PDF's bytes for $params, printed by $printedBy (the signed-in user's name when null).
     *
     * @param  array<string, mixed>  $params
     */
    public function pdf(array $params, AccessContext $access, ?string $printedBy): string;
}
