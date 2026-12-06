<?php

declare(strict_types=1);

namespace App\Platform\Files;

/**
 * What XlsxCells::scan() read from a workbook's first sheet that openspout cannot tell: whether it holds any formula,
 * and each number cell's value as the file stores it (`<v>` text, by cell reference), so an amount is read from its
 * text and never through a float. A formula saved with no result is refused by scan() itself.
 */
final readonly class SheetScan
{
    /**
     * @param  array<string, string>  $numbers  cell reference => stored text
     */
    public function __construct(public bool $formulas, private array $numbers) {}

    /** The stored text of the number cell at $ref (`E4`), or null when it holds no number. */
    public function number(string $ref): ?string
    {
        return $this->numbers[$ref] ?? null;
    }
}
