<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ui;

use App\Platform\Ui\Contracts\PartyLabel;

/** The Anchor fixture module's party names: every supplier id it is asked about, as "Fixture supplier <id>"; and a find for any term. */
final class FixturePartyLabel implements PartyLabel
{
    public function labels(string $kind, array $ids): array
    {
        $labels = [];
        foreach ($kind === 'supplier' ? $ids : [] as $id) {
            $labels[$id] = 'Fixture supplier '.$id;
        }

        return $labels;
    }

    /** Any supplier term finds one: "fixture-<term>", named "Fixture supplier <term>". */
    public function search(string $kind, string $term, int $limit): array
    {
        return $kind === 'supplier' && trim($term) !== '' && $limit > 0 ? ['fixture-'.trim($term) => 'Fixture supplier '.trim($term)] : [];
    }
}
