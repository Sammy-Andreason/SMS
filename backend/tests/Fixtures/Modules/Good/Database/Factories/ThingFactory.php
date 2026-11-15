<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Good\Database\Factories;

/** Canary: the factory another module's factory may name, once it declares Good (never Good's models). */
class ThingFactory
{
    public function name(): string
    {
        return 'for a test';
    }
}
