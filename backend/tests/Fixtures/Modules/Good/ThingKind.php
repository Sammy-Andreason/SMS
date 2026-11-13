<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Good;

/** An enum at Good's root: readable beside the models when Good is a declared core module. */
enum ThingKind: string
{
    case Plain = 'plain';
}
