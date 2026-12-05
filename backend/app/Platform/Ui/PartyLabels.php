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
 * by its kind and the end of its id ("Student 9eec25a4"); and they find parties by what is typed (search()). Ledger
 * names no module: it renders these.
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
        $named = $this->named($kind, $ids);

        $labels = [];
        foreach ($ids as $id) {
            $labels[$id] = $named[$id] ?? self::fallback($kind, $id);
        }

        return $labels;
    }

    /**
     * Which of $ids of the party kind $kind some module that is on names: a party the school knows (no fallback). An
     * id of another school's party is unknown here (each module reads under row-level security).
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function known(string $kind, array $ids): array
    {
        return array_keys($this->named($kind, array_values(array_unique($ids))));
    }

    /**
     * The parties of the kind $kind that the modules that are on find by $term (PartyLabel::search), in module order,
     * at most $limit, by id with their labels: the party picker's find box (phase L review I1). Nothing typed finds
     * nothing; a module that is off is not asked, so finds nothing.
     *
     * @return array<string, string>
     */
    public function search(string $kind, string $term, int $limit): array
    {
        if (trim($term) === '' || $limit < 1) {
            return [];
        }

        $found = [];
        foreach ($this->modules->all as $manifest) {
            if ($manifest->partyLabels === [] || ! $this->schoolModules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->partyLabels as $class) {
                $source = app($class);
                if (! $source instanceof PartyLabel || count($found) >= $limit) {
                    continue;
                }
                $found += $source->search($kind, $term, $limit - count($found));
            }
        }

        return array_slice($found, 0, $limit, true);
    }

    /**
     * What the modules that are on name of $ids, in module order (each names what the ones before it did not).
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function named(string $kind, array $ids): array
    {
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

        return $named;
    }

    /** A party no module names: its kind in words (as stored, for a kind without words) and the last 8 characters of its id. */
    public static function fallback(string $kind, string $id): string
    {
        $key = 'ui.party.'.$kind;

        return (string) __('ui.party.fallback', ['kind' => Lang::has($key) ? __($key) : $kind, 'id' => substr($id, -8)]);
    }
}
