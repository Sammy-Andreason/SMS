<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use Livewire\Attributes\Locked;

/**
 * "Post on today's date instead" on a money form (design 5.4, D19; the kit's `ui::field.post-on-today`): offered only
 * once a save was refused because the fact date's month is closed, and then sent to the Action, which posts on the
 * school's today and keeps the fact date. Needs HandlesFieldErrors on the same component (its $refusedKey).
 */
trait OffersPostOnToday
{
    public bool $postOnToday = false;

    /** Set once a save is refused for a closed month: then "post on today's date instead" is offered. */
    #[Locked]
    public bool $offerPostOnToday = false;

    /** After a refused save: offered from now on when the refusal was the Action's closed month ($closedKey). */
    protected function offerPostOnTodayAfter(string $closedKey): void
    {
        $this->offerPostOnToday = $this->offerPostOnToday || $this->refusedKey === $closedKey;
    }

    /** Neither asked nor offered (the date or what is paid changed). */
    protected function clearPostOnToday(): void
    {
        $this->reset('postOnToday', 'offerPostOnToday');
    }
}
