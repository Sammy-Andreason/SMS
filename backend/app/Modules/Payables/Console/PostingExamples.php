<?php

declare(strict_types=1);

namespace App\Modules\Payables\Console;

use App\Modules\Payables\Documents\PostingExamplesPdf;
use App\Platform\Reporting\Console\WritesSchoolPdf;

/**
 * `payables:posting-examples --school=<slug> [--output=<file>]` (design 10.5; plan G5): writes the worked examples of
 * the payables posting recipes, P11 to P14, at the school's own accounts (Documents\PostingExamplesPdf) as one PDF for
 * its accountant to sign off, as `fees:posting-examples` does for fees. Refused while Payables is not switched on, with
 * no account a bill may be charged to, or with no bank or petty cash account.
 */
final class PostingExamples extends WritesSchoolPdf
{
    protected $signature = 'payables:posting-examples';

    protected $description = 'Write the worked examples of the payables posting recipes as a PDF for the school\'s accountant to sign off';

    protected function fileStem(): string
    {
        return 'payables-posting-examples';
    }

    protected function refusal(): ?string
    {
        return app(PostingExamplesPdf::class)->refusal();
    }

    protected function pdf(): string
    {
        return app(PostingExamplesPdf::class)->render((string) __('reports.console.printed_by'));
    }
}
