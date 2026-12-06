<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

/**
 * The import form's tick "these are new lines, import them" (plan F2, review I2), tied to what the preview showed
 * (F2 fix round 2): the file's SHA-256 and how many new lines dated inside a period already imported it counted. The
 * import (and its job) refuse it when the file or the count it finds under the lock differs.
 */
final readonly class OverlapConfirmation
{
    public function __construct(public string $sha256, public int $count) {}

    /** Whether it confirms exactly $count overlapping lines of the file whose SHA-256 is $sha256. */
    public function covers(string $sha256, int $count): bool
    {
        return $this->sha256 === $sha256 && $this->count === $count;
    }
}
