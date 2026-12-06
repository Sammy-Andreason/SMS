<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Platform\Files\SheetRefused;
use RuntimeException;

/**
 * StudentSheetReader cannot take rows from the file: not a workbook, no header, a bad header, too many rows or
 * none. Carries the messages for the header row; none quotes a cell's value.
 */
final class UnreadableSheet extends RuntimeException
{
    /**
     * @param  list<string>  $messages
     */
    public function __construct(public readonly array $messages)
    {
        parent::__construct('The import file cannot be read.');
    }

    public static function unreadable(): self
    {
        return new self([(string) __('people.import.error.unreadable')]);
    }

    /** The sheet as SheetFile refused it: a formula saved with no result by its cell, anything else unreadable. */
    public static function refused(SheetRefused $refused): self
    {
        return $refused->reason === SheetRefused::FORMULA_UNSAVED
            ? new self([(string) __('people.import.error.formula_unsaved', ['cell' => (string) $refused->cell])])
            : self::unreadable();
    }
}
