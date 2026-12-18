<?php

declare(strict_types=1);

namespace App\Platform\Files\Http;

use App\Platform\Files\Models\StoredFile;
use Dedoc\Scramble\Attributes\ExcludeRouteFromDocs;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /api/v1/files/{tenant}/{file}: one stored file, behind a link FileStore::appUrl() signed, for the app to open
 * with no token and no session (plan F2, P10). `signed` checks the link and `school.signed` sets its school; the file
 * binds within that school, so another school's file is a 404, the same as one that does not exist. A PDF or a
 * picture (DownloadFile::SHOWN) is shown inline, anything else is an attachment; both with nosniff and no caching.
 * Kept out of the API description: it answers a file, not JSON.
 */
final class AppDownloadFile
{
    #[ExcludeRouteFromDocs]
    public function __invoke(StoredFile $file): StreamedResponse
    {
        return DownloadFile::respond($file, inline: true);
    }
}
