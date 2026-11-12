<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final class Classified
{
    public function __construct(public DataClass $class) {}
}
