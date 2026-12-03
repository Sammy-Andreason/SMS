<?php

declare(strict_types=1);

namespace App\Modules\Fees\Console;

use App\Modules\Fees\Documents\PostingExamplesPdf;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Tenancy\Console\SchoolCommand;
use App\Platform\Tenancy\Models\School;
use Symfony\Component\Console\Input\InputOption;

/**
 * `fees:posting-examples --school=<slug> [--output=<file>]` (design 10.5): writes the worked examples of the fee
 * posting recipes at the school's own accounts (Documents\PostingExamplesPdf) as one PDF for its accountant to read and
 * sign off before fees go live; by default `posting-examples-<slug>.pdf` in the current directory, or in --output when
 * it is a directory (as it must be with --all-schools). Reads no student or payment, writes nothing to the database,
 * and prints only where the file went. Refused (non-zero) while the school's Books setup is not complete (the examples
 * need its chart and mappings), with no live plan head or no money account, and when the file cannot be written.
 */
final class PostingExamples extends SchoolCommand
{
    protected $signature = 'fees:posting-examples';

    protected $description = 'Write the worked examples of the fee posting recipes as a PDF for the school\'s accountant to sign off';

    protected function configure(): void
    {
        parent::configure();

        $this->addOption('output', null, InputOption::VALUE_REQUIRED, (string) __('fees.posting_examples.output_option'));
    }

    protected function handleForSchool(School $school): int
    {
        if (! app(BooksSetup::class)->isComplete()) {
            return $this->refuse($school, 'fees.posting_examples.books_not_set_up');
        }
        $examples = app(PostingExamplesPdf::class);
        $refusal = $examples->refusal();
        if ($refusal !== null) {
            return $this->refuse($school, $refusal);
        }

        // With --all-schools, --output is a directory each school's file goes into (review M5): one file for them all
        // would keep only the last school's examples.
        $output = $this->option('output');
        $output = is_string($output) && $output !== '' ? $output : null;
        $file = "posting-examples-{$school->slug}.pdf";
        if ($this->option('all-schools') === true && $output !== null && ! is_dir($output)) {
            return $this->refuse($school, 'fees.posting_examples.output_not_directory');
        }
        $path = match (true) {
            $output === null => getcwd().'/'.$file,
            is_dir($output) => rtrim($output, '/').'/'.$file,
            default => $output,
        };

        $pdf = $examples->render((string) __('fees.posting_examples.printed_by'));
        // A failed write is answered in words, not with PHP's warning (review N6).
        if (@file_put_contents($path, $pdf) === false) {
            return $this->refuse($school, 'fees.posting_examples.not_written', ['path' => $path]);
        }

        $this->components->info($school->slug.': '.__('fees.posting_examples.written', ['path' => $path]));

        return self::SUCCESS;
    }

    /** @param  array<string, string>  $replace */
    private function refuse(School $school, string $key, array $replace = []): int
    {
        $this->components->error($school->slug.': '.__($key, $replace));

        return self::FAILURE;
    }
}
