<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Bad\Database\Factories;

use Tests\Fixtures\Modules\Good\Database\Factories\ThingFactory;
use Tests\Fixtures\Modules\Good\Models\Thing;

/**
 * Canary: a factory may create the core rows its own rows hang off (People's factories create School rows), and name a
 * declared module's factory (not its models).
 */
class BadThingFactory
{
    public function thing(): Thing
    {
        return Thing::query()->create(['name' => (new ThingFactory)->name()]);
    }
}
