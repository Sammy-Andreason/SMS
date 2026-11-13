<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Console;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * A console command that works inside a school. Every subclass gets `--school=<slug>`
 * and `--all-schools`; exactly one is required. `handleForSchool()` runs once per
 * school inside `CurrentSchool::run` (active schools only for `--all-schools`).
 * With `--school`, an exception is thrown as it is. With `--all-schools`, a school that throws is reported and
 * the run carries on with the rest, then exits non-zero.
 */
abstract class SchoolCommand extends Command
{
    abstract protected function handleForSchool(School $school): int;

    final public function handle(CurrentSchool $current): int
    {
        $slug = $this->option('school');
        $all = (bool) $this->option('all-schools');

        if ((is_string($slug) && $slug !== '') === $all) {
            $this->components->error(__('Pass exactly one of --school=<slug> or --all-schools.'));

            return self::INVALID;
        }

        if ($all) {
            $schools = School::query()->where('is_active', true)->orderBy('slug')->get();
        } else {
            $school = School::query()->where('slug', is_string($slug) ? $slug : '')->first();

            if ($school === null) {
                $this->components->error(__('No school with the slug ":slug".', ['slug' => is_string($slug) ? $slug : '']));

                return self::FAILURE;
            }

            $schools = collect([$school]);
        }

        $exit = self::SUCCESS;

        foreach ($schools as $school) {
            try {
                $result = $current->run($school, fn (School $s): int => $this->handleForSchool($s));
            } catch (Throwable $e) {
                if (! $all) {
                    throw $e;
                }

                // One school's failure must not stop a nightly run for every school after it.
                report($e);
                $this->components->error(__('console.school_failed', ['slug' => $school->slug, 'message' => $e->getMessage()]));
                $result = self::FAILURE;
            }

            $exit = max($exit, $result);
        }

        return $exit;
    }

    protected function configure(): void
    {
        parent::configure();

        $this->addOption('school', null, InputOption::VALUE_REQUIRED, __('Run for the school with this slug'));
        $this->addOption('all-schools', null, InputOption::VALUE_NONE, __('Run once for every active school'));
    }
}
