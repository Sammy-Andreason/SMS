<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Approvals\InboxHomeCard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\Contracts\HomeCard;
use App\Platform\Ui\Contracts\HomeCardNote;

/**
 * The cards the school's home shows (manifest `homeCards`): one per card of a module that is on in the current school
 * (SchoolModules::isOn, as Navigation asks it) whose permission $access holds, in module order, after the Platform's own
 * (the approvals inbox). A card is built (and counts) only when its permission is held, and a card with no items is left
 * out. A card that says something in words instead (HomeCardNote) shows that note and no item.
 */
final readonly class HomeCards
{
    /** The Platform's own cards, before the modules': the approvals inbox (plan M16). */
    private const array PLATFORM_CARDS = [InboxHomeCard::class];

    public function __construct(private ModuleList $modules, private SchoolModules $schoolModules) {}

    /**
     * @return list<array{title: string, items: list<array{label: string, count: int, url: string}>, note: string|null}>
     */
    public function for(AccessContext $access): array
    {
        $classes = self::PLATFORM_CARDS;
        foreach ($this->modules->all as $manifest) {
            if ($manifest->homeCards !== [] && $this->schoolModules->isOn($manifest->key)) {
                array_push($classes, ...$manifest->homeCards);
            }
        }

        $cards = [];
        foreach ($classes as $class) {
            $card = app($class);
            if ($card instanceof HomeCard && $access->can($card->permission())) {
                $note = $card instanceof HomeCardNote ? $card->note($access) : null;
                if ($note !== null) {
                    $cards[] = ['title' => $card->title(), 'items' => [], 'note' => $note];

                    continue;
                }

                $items = $card->items($access);
                // A card with nothing to list (the inbox of a viewer with no queue) is not shown.
                if ($items !== []) {
                    $cards[] = ['title' => $card->title(), 'items' => $items, 'note' => null];
                }
            }
        }

        return $cards;
    }
}
