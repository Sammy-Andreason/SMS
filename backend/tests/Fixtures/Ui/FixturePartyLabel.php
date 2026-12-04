<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ui;

use App\Platform\Ui\Contracts\PartyLabel;

/** The Anchor fixture module's party names: every supplier id it is asked about, as "Fixture supplier <id>". */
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
}
