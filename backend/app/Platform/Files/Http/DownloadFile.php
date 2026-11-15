<?php

declare(strict_types=1);

namespace App\Platform\Files\Http;

use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /s/{school:slug}/files/{file}: one stored file, behind a link FileStore::temporaryUrl() signed. The route checks
 * the signature (`signed`) and the staff permission; the file binds within the current school, so another school's
 * file is a 404, the same as one that does not exist. Always an attachment with its stored type and nosniff, never
 * shown inline, so an upload can never run as a page of the app.
 */
final class DownloadFile
{
    /** $school is bound only so $file binds by name: the tenant middleware has already made it the current school. */
    public function __invoke(School $school, StoredFile $file): StreamedResponse
    {
        return Storage::disk($file->disk)->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
