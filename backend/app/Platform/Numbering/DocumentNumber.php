<?php

declare(strict_types=1);

namespace App\Platform\Numbering;

/** A document's number (D28): the counter's value it took, and that value in the school's pattern. */
final readonly class DocumentNumber
{
    public function __construct(public int $sequence, public string $number) {}
}
