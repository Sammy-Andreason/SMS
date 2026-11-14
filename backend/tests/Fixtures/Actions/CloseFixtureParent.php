<?php

declare(strict_types=1);

namespace Tests\Fixtures\Actions;

use App\Platform\Http\FieldError;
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

        // The Action's own rule about a row, as a module Action would refuse.
        if ($parent->name === 'locked') {
            throw new FieldError('status', 'fixture.things.locked');
        }

        $parent->status = FixtureStatus::Closed->value;
        $parent->save();
    }
}
