<?php

declare(strict_types=1);

namespace App\Platform\Files\Http;

use App\Platform\Files\Models\StoredFile;
use Dedoc\Scramble\Attributes\ExcludeRouteFromDocs;
use Illuminate\Support\Facades\Storage;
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
        $headers = [
            'Content-Type' => $file->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        $disk = Storage::disk($file->disk);

        return in_array($file->mime, DownloadFile::SHOWN, true)
            ? $disk->response($file->path, $file->original_name, $headers, 'inline')
            : $disk->download($file->path, $file->original_name, $headers);
    }
}
