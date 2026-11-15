<?php

declare(strict_types=1);

namespace App\Platform\Files\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On Livewire's preview of a chosen upload (livewire.preview-file): the file is not yet re-encoded, so it still
 * carries its EXIF (a phone photo's location), and Livewire serves it public and cached for a year. This makes it
 * private and uncached. Added to Livewire's FilePreviewController middleware in AppServiceProvider.
 */
final class NoStoreFilePreview
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->remove('Expires');
        $response->headers->remove('Last-Modified');

        return $response;
    }
}
