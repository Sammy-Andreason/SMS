<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

use App\Platform\Authorization\AccessContext;

/**
 * A card a module puts on the school's home (manifest `homeCards`; Ui\HomeCards): shown while the module is on and
 * the viewer holds permission(); its items are counts with a link each (the accountant's Needs attention, fees design
 * 6.2). The Platform names no module: it renders these.
 */
interface HomeCard
{
    /** The card's title, translated. */
    public function title(): string;

    /** The permission (one of the module's own) that shows the card. */
    public function permission(): string;

    /**
     * What the card counts for $access (the viewer HomeCards was given), in order: a label (translated), how many, and
     * where they are.
     *
     * @return list<array{label: string, count: int, url: string}>
     */
    public function items(AccessContext $access): array;
}
