<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Console;

use App\Modules\Ledger\Actions\ResetBooksSetup;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Console\Command;

/**
 * `ledger:reset-books --school=<slug> --reason="..."`: the platform owner takes one school's Books setup back to the
 * state before setup (ResetBooksSetup), for a start month or switch-over date mistyped before anything is posted.
 * One school by name only (no --all-schools), with a reason, once confirmed; nothing runs it on a schedule. A
 * refusal is printed and exits non-zero.
 */
final class ResetBooksSetupCommand extends Command
{
    protected $signature = 'ledger:reset-books {--school= : The slug of the school} {--reason= : Why the setup is reset (audited)}';

    protected $description = 'Reset a school\'s Books setup while nothing is posted, so its accountant can set it up again';

    public function handle(CurrentSchool $current): int
    {
        $slug = $this->option('school');
        $reason = $this->option('reason');
        if (! is_string($slug) || $slug === '' || ! is_string($reason) || trim($reason) === '') {
            $this->components->error(__('ledger.books.reset.usage'));

            return self::INVALID;
        }

        $school = School::query()->where('slug', $slug)->first();
        if ($school === null) {
            $this->components->error(__('No school with the slug ":slug".', ['slug' => $slug]));

            return self::FAILURE;
        }

        if (! $this->confirm(__('ledger.books.reset.confirm', ['school' => $school->slug]))) {
            return self::FAILURE;
        }

        try {
            $current->run($school, fn () => app(ResetBooksSetup::class)->handle($reason));
        } catch (FieldError $e) {
            $this->components->error($school->slug.': '.__($e->messageKey));

            return self::FAILURE;
        }

        $this->components->info($school->slug.': '.__('ledger.books.reset.done'));

        return self::SUCCESS;
    }
}
