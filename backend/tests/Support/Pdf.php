<?php

declare(strict_types=1);

namespace Tests\Support;

/** Test files: the smallest bytes finfo reads as a PDF. */
final class Pdf
{
    public static function bytes(string $body = 'document'): string
    {
        return "%PDF-1.4\n% {$body}\n%%EOF\n";
    }
}
