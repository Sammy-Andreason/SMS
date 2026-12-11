<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public forms' size limit (website plan W11): a request whose body is over MAX_BYTES is refused with 413 (the
 * site's refusal page, N27) before anything reads it. Measured on what PHP parsed of it (every field's name and value,
 * however deep, and the size of any uploaded file), or on the raw body when it was not a form (nothing parsed), so a
 * chunked request with no length is measured too. Parsed values are counted as bytes of UTF-8, so a full message in
 * Dzongkha (2,000 characters, about 6 KB) passes, though its percent-encoded body is about 18 KB. A body over PHP's
 * post_max_size never gets here: the framework's ValidatePostSize refuses it with the same 413 first.
 */
final class LimitFormBody
{
    public const int MAX_BYTES = 16 * 1024;

    public function handle(Request $request, Closure $next): Response
    {
        $parsed = self::bytesOf($request->request->all()) + self::bytesOf($request->query->all());
        $files = $request->allFiles();
        array_walk_recursive($files, function (mixed $file) use (&$parsed): void {
            $parsed += $file instanceof UploadedFile ? (int) $file->getSize() : 0;
        });

        // The raw body counts only when PHP did not parse it into fields (not a form post): percent-encoding triples a
        // letter of Dzongkha, and the parsed fields already measure a form.
        $raw = $request->request->count() === 0 ? strlen((string) $request->getContent()) : 0;

        if (max($parsed, $raw) > self::MAX_BYTES) {
            abort(413);
        }

        $response = $next($request);

        return $response instanceof Response ? $response : throw new \LogicException('A route answered without a response.');
    }

    /** The bytes of every key and string value in $values, however deep. */
    private static function bytesOf(mixed $values): int
    {
        if (! is_array($values)) {
            return is_scalar($values) ? strlen((string) $values) : 0;
        }

        $bytes = 0;
        foreach ($values as $key => $value) {
            $bytes += strlen((string) $key) + self::bytesOf($value);
        }

        return $bytes;
    }
}
