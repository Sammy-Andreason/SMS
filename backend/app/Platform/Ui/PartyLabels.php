<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\Contracts\PartyLabel;
use Illuminate\Support\Facades\Lang;

/**
 * The names of a control account's parties (manifest `partyLabels`): each module that is on in the current school
 * (SchoolModules::isOn), in module order, names what the modules before it did not; an id no module names is shown
 * by its kind and the end of its id ("Student 9eec25a4"). Ledger names no module: it renders these.
 */
final readonly class PartyLabels
{
    public function __construct(private ModuleList $modules, private SchoolModules $schoolModules) {}

    /**
     * The label of each of $ids of the party kind $kind, by id, in the order given (each id once).
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function for(string $kind, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $named = [];
        foreach ($this->modules->all as $manifest) {
            if ($manifest->partyLabels === [] || ! $this->schoolModules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->partyLabels as $class) {
                $unnamed = array_values(array_filter($ids, fn (string $id): bool => ! isset($named[$id])));
                $source = app($class);
                if ($unnamed === [] || ! $source instanceof PartyLabel) {
                    continue;
                }
                foreach ($source->labels($kind, $unnamed) as $id => $label) {
                    if (in_array($id, $unnamed, true)) {
                        $named[$id] = $label;
                    }
                }
            }
        }

        $labels = [];
        foreach ($ids as $id) {
            $labels[$id] = $named[$id] ?? self::fallback($kind, $id);
        }

        return $labels;
    }

    /** A party no module names: its kind in words (as stored, for a kind without words) and the last 8 characters of its id. */
    public static function fallback(string $kind, string $id): string
    {
        $key = 'ui.party.'.$kind;

        return (string) __('ui.party.fallback', ['kind' => Lang::has($key) ? __($key) : $kind, 'id' => substr($id, -8)]);
    }
}
