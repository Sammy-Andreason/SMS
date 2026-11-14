<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use RuntimeException;

/**
 * An import row the commit could not save (an Action refused it, or its section is gone): the whole commit is
 * rolled back and the import fails with this message on this row. The message names a column, never a value.
 */
final class RowRefused extends RuntimeException
{
    public function __construct(public readonly int $row, public readonly string $reason)
    {
        parent::__construct("Import row {$row} was refused.");
    }
}
