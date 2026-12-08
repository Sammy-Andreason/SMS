<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Console;

use App\Platform\Tenancy\Console\SchoolCommand;
use App\Platform\Tenancy\Models\School;
use Symfony\Component\Console\Input\InputOption;

/**
 * A console command that writes one PDF per school for its accountant (plan G5: `payables:posting-examples` and
 * `banking:posting-examples`, as Fees' own `fees:posting-examples`): `--output=<file or directory>`, by default
 * `<fileStem()>-<slug>.pdf` in the current directory; with --all-schools, --output must be a directory, so each school's
 * file goes into it. Refused (non-zero) with the subclass's refusal() in words, and when the file cannot be written.
 * Writes nothing to the database and prints only where the file went.
 */
abstract class WritesSchoolPdf extends SchoolCommand
{
    /** The file's name before `-<slug>.pdf`. */
    abstract protected function fileStem(): string;

    /** Why the school's PDF cannot be made, as a translation key, or null. */
    abstract protected function refusal(): ?string;

    /** The PDF's bytes for the current school. */
    abstract protected function pdf(): string;

    protected function configure(): void
    {
        parent::configure();

        $this->addOption('output', null, InputOption::VALUE_REQUIRED, (string) __('reports.console.output_option'));
    }

    protected function handleForSchool(School $school): int
    {
        $refusal = $this->refusal();
        if ($refusal !== null) {
            return $this->refuse($school, $refusal);
        }

        $output = $this->option('output');
        $output = is_string($output) && $output !== '' ? $output : null;
        $file = "{$this->fileStem()}-{$school->slug}.pdf";
        if ($this->option('all-schools') === true && $output !== null && ! is_dir($output)) {
            return $this->refuse($school, 'reports.console.output_not_directory');
        }
        $path = match (true) {
            $output === null => getcwd().'/'.$file,
            is_dir($output) => rtrim($output, '/').'/'.$file,
            default => $output,
        };

        // A failed write is answered in words, not with PHP's warning.
        if (@file_put_contents($path, $this->pdf()) === false) {
            return $this->refuse($school, 'reports.console.not_written', ['path' => $path]);
        }

        $this->components->info($school->slug.': '.__('reports.console.written', ['path' => $path]));

        return self::SUCCESS;
    }

    /** @param  array<string, string>  $replace */
    private function refuse(School $school, string $key, array $replace = []): int
    {
        $this->components->error($school->slug.': '.__($key, $replace));

        return self::FAILURE;
    }
}
