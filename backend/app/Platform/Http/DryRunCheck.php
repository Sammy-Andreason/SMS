<?php

declare(strict_types=1);

namespace App\Platform\Http;

use App\Platform\Database\CurrentDatabase;
use Illuminate\Http\Response;

/**
 * GET /dryrun, in the pilot dry run's environment only (APP_ENV=dryrun, .env.dryrun.example; C16 review I1): which
 * database the served app is on, so the owner sees it is the copy before entering a real receipt. Anywhere else it is
 * not found, and routes/web.php registers it only there.
 */
final class DryRunCheck
{
    public const string ENVIRONMENT = 'dryrun';

    public function __invoke(): Response
    {
        abort_unless(app()->environment(self::ENVIRONMENT), 404);

        return response((string) __('dryrun.check', ['database' => CurrentDatabase::name()]), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
