<?php

declare(strict_types=1);

namespace App\Modules\Banking\Console;

use App\Modules\Banking\Documents\PostingExamplesPdf;
use App\Platform\Reporting\Console\WritesSchoolPdf;

/**
 * `banking:posting-examples --school=<slug> [--output=<file>]` (design 10.5; plan G5): writes the worked examples of
 * the banking posting recipes, P15 to P17, at the school's own accounts (Documents\PostingExamplesPdf) as one PDF for
 * its accountant to sign off, as `fees:posting-examples` does for fees. Refused while Banking is not switched on, or
 * with no bank or cash account.
 */
final class PostingExamples extends WritesSchoolPdf
{
    protected $signature = 'banking:posting-examples';

    protected $description = 'Write the worked examples of the banking posting recipes as a PDF for the school\'s accountant to sign off';

    protected function fileStem(): string
    {
        return 'banking-posting-examples';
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
