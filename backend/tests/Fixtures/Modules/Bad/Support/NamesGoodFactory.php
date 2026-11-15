<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Bad\Support;

use Tests\Fixtures\Modules\Good\Database\Factories\ThingFactory;

/** Canary: only a factory may name another module's factory; any other file that does is reported, declared or not. */
final class NamesGoodFactory
{
    public function name(): string
    {
        return (new ThingFactory)->name();
    }
}
