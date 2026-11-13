<?php

declare(strict_types=1);

namespace App\Modules\School;

/**
 * Whether a section is in use or was made by mistake (owner decision O12): a voided section keeps its row, is left
 * out of lists, pickers and CopySectionsForward, and takes no more placements.
 */
enum SectionStatus: string
{
    case Active = 'active';
    case Void = 'void';
}
