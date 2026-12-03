<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\Contracts\HomeCard;

/**
 * The cards the school's home shows (manifest `homeCards`): one per card of a module that is on in the current school
 * (SchoolModules::isOn, as Navigation asks it) whose permission $access holds, in module order. A card is built (and
 * counts) only when it is shown.
 */
final readonly class HomeCards
{
    public function __construct(private ModuleList $modules, private SchoolModules $schoolModules) {}

    /**
     * @return list<array{title: string, items: list<array{label: string, count: int, url: string}>}>
     */
    public function for(AccessContext $access): array
    {
        $cards = [];
        foreach ($this->modules->all as $manifest) {
            if ($manifest->homeCards === [] || ! $this->schoolModules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->homeCards as $class) {
                $card = app($class);
                if ($card instanceof HomeCard && $access->can($card->permission())) {
                    $cards[] = ['title' => $card->title(), 'items' => $card->items()];
                }
            }
        }

        return $cards;
    }
}
