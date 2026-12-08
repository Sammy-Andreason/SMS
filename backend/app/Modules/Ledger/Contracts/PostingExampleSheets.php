<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * The worked examples of a module's posting recipes as one A4 PDF for the school's accountant to sign off (design
 * 10.5; plan G5: Fees' P1 to P10, Payables' P11 to P14 and Banking's P15 to P17, each through ModulePostingExamples):
 * each example's date, narration and lines at the school's own accounts ("code name"; a mapping key when the chart
 * has no account for it), then the sign-off. Reads only the chart; never stored.
 */
interface PostingExampleSheets
{
    /**
     * The view's data: the title, who printed it, and each example as the accountant reads it.
     *
     * @param  list<PostingExample>  $examples
     * @return array{title: string, intro: string, signOff: string, printedBy: string, examples: list<array{code: string, title: string, explanation: string, on: string, description: string, source: string, opening: bool, lines: list<array{account: string, party: string, debit: string, credit: string}>}>}
     */
    public function contents(string $title, string $intro, string $signOff, array $examples, string $printedBy): array;

    /**
     * The PDF's bytes.
     *
     * @param  list<PostingExample>  $examples
     */
    public function render(string $title, string $intro, string $signOff, array $examples, string $printedBy): string;
}
