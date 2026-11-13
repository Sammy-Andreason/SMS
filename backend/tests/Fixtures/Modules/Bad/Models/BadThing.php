<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Bad\Models;

use Tests\Fixtures\Modules\Good\Models\Thing;

/** Canary: a model that reaches into another module's model (a cross-module relation in the making). */
class BadThing
{
    public function thing(): Thing
    {
        return new Thing;
    }
}
