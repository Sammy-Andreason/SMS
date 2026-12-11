<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public forms' size limit (website plan W11): a request whose body is over MAX_BYTES is refused with 413 (the
 * site's refusal page, N27) before anything reads it. Measured two ways, the larger counting: what PHP parsed of it
 * (every field's name and value, however deep, and the size of any uploaded file), and the raw body as PHP kept it,
 * percent-decoded (so what PHP parsed into no field counts too; a chunked request with no length is measured as
 * well). Both count bytes of UTF-8, so a full message in Dzongkha (2,000 characters, about 6 KB) passes, though its
 * percent-encoded body is about 18 KB. A body over PHP's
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
            // getSize() is false only for a file gone from disk, and false adds as 0: the cast changes nothing.
            $parsed += $file instanceof UploadedFile ? (int) $file->getSize() : 0; // @pest-mutate-ignore: RemoveIntegerCast
        });

        // The raw body too, percent-decoded (percent-encoding triples a letter of Dzongkha), for what PHP parsed into no
        // field: a pair with no name, anything past max_input_vars, a body that is not a form. A multipart body is
        // not kept by PHP (empty here); its fields and files are measured above.
        // getContent() is a string unless asked for a resource, so the cast changes nothing.
        $raw = strlen(urldecode((string) $request->getContent())); // @pest-mutate-ignore: RemoveStringCast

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
