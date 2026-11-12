<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

enum FixtureStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
