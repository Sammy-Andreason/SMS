<?php

declare(strict_types=1);

namespace App\Platform\Files\Http;

use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /s/{school:slug}/files/{file}: one stored file, behind a link FileStore::temporaryUrl() signed. The route checks
 * the signature (`signed`) and the staff permission; the file binds within the current school, so another school's
 * file is a 404, the same as one that does not exist. An attachment with its stored type and nosniff; shown inline
 * only when the signed link asks it (`inline=1`, live test M6) and the file is a PDF or a picture, the types the store
 * takes as photos and the app makes as documents, never anything a browser could run as a page of the app.
 */
final class DownloadFile
{
    /** The types a link may ask the browser to show. */
    public const array SHOWN = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    /** $school is bound only so $file binds by name: the tenant middleware has already made it the current school. */
    public function __invoke(Request $request, School $school, StoredFile $file): StreamedResponse
    {
        return self::respond($file, $request->query('inline') === '1');
    }

    /**
     * $file with its stored type, nosniff and no caching: shown inline when $inline and it is a PDF or a picture
     * (SHOWN), else an attachment. AppDownloadFile answers the app's signed link with it too.
     */
    public static function respond(StoredFile $file, bool $inline): StreamedResponse
    {
        $headers = [
            'Content-Type' => $file->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        $disk = Storage::disk($file->disk);

        return $inline && in_array($file->mime, self::SHOWN, true)
            ? $disk->response($file->path, $file->original_name, $headers, 'inline')
            : $disk->download($file->path, $file->original_name, $headers);
    }
}
