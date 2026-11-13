<?php

declare(strict_types=1);

namespace Tests\Fixtures\Actions;

use App\Platform\Tenancy\CurrentSchool;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Fixtures\Models\FixtureStatus;

/** The module Action behind FixtureTable's row action: closes a fixture parent of the current school. */
final readonly class CloseFixtureParent
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(FixtureParent $parent): void
    {
        $this->current->require();

        $parent->status = FixtureStatus::Closed->value;
        $parent->save();
    }
}
