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

    /** The sheet as SheetFile refused it: a formula with no saved result or a number too long by its cell, too large, or unreadable. */
    public static function refused(SheetRefused $refused): self
    {
        return match ($refused->reason) {
            SheetRefused::FORMULA_UNSAVED => new self([(string) __('people.import.error.formula_unsaved', ['cell' => (string) $refused->cell])]),
            SheetRefused::NUMBER_TOO_LONG => new self([(string) __('people.import.error.number_too_long', ['cell' => (string) $refused->cell])]),
            SheetRefused::TOO_LARGE => new self([(string) __('people.import.error.too_large')]),
            default => self::unreadable(),
        };
    }
}
