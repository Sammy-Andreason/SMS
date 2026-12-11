<?php

declare(strict_types=1);

namespace App\Platform\Http;

use Illuminate\Http\Response;

/**
 * GET /robots.txt on a staff host (website plan N30): every search engine is kept out of the whole host, the schools'
 * sites under /site/{slug} included. A school's own domain answers its own robots.txt (the Website module's).
 */
final class StaffRobots
{
    public function __invoke(): Response
    {
        return response("User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
