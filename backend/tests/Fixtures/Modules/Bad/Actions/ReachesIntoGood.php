<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Bad\Actions;

use Tests\Fixtures\Modules\Good\Actions\DoThing;
use Tests\Fixtures\Modules\Good\Models\Thing;
use Tests\Fixtures\Modules\Good\ThingKind;
use Tests\Fixtures\Modules\Good\ThingRules;

/**
 * Canary: uses Good's Action and root class (never allowed), its root enum (allowed for a declared core module),
 * and writes Good's model three ways (never allowed outside Good).
 */
class ReachesIntoGood
{
    public function handle(DoThing $action, ThingRules $rules): ThingKind
    {
        Thing::create(['name' => 'made here']);
        Thing::query()->create(['name' => 'made here too']);
        Thing::query()->where('name', 'x')->update(['name' => 'y']);

        // Reading is what the core tier allows.
        Thing::query()->where('name', 'x')->first();

        return ThingKind::Plain;
    }
}
