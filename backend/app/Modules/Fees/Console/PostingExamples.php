<?php

declare(strict_types=1);

namespace App\Modules\Fees\Console;

use App\Modules\Fees\Documents\PostingExamplesPdf;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Reporting\Console\WritesSchoolPdf;

/**
 * `fees:posting-examples --school=<slug> [--output=<file>]` (design 10.5): writes the worked examples of the fee
 * posting recipes at the school's own accounts (Documents\PostingExamplesPdf) as one PDF for its accountant to read and
 * sign off before fees go live. Reads no student or payment. Refused while the school's Books setup is not complete
 * (the examples need its chart and mappings), with no live plan head or no money account.
 */
final class PostingExamples extends WritesSchoolPdf
{
    protected $signature = 'fees:posting-examples';

    protected $description = 'Write the worked examples of the fee posting recipes as a PDF for the school\'s accountant to sign off';

    protected function fileStem(): string
    {
        return 'posting-examples';
    }

    protected function refusal(): ?string
    {
        return app(BooksSetup::class)->isComplete() ? app(PostingExamplesPdf::class)->refusal() : 'fees.posting_examples.books_not_set_up';
    }

    protected function pdf(): string
    {
        return app(PostingExamplesPdf::class)->render((string) __('reports.console.printed_by'));
    }
}
