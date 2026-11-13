<?php

declare(strict_types=1);

namespace App\Platform\Database;

use BackedEnum;
use InvalidArgumentException;

/** The cases an `enum_check` column allows: all of the enum's, or those a static method of it returns. */
final class EnumCases
{
    /**
     * @param  class-string<BackedEnum>  $enum
     * @return list<BackedEnum>
     */
    public static function of(string $enum, ?string $method = null): array
    {
        if ($method === null) {
            return $enum::cases();
        }

        $callable = [$enum, $method];

        if (! is_callable($callable)) {
            throw new InvalidArgumentException("[{$enum}::{$method}] is not a static method of the enum.");
        }

        $cases = $callable();

        if (! is_array($cases) || $cases === []) {
            throw new InvalidArgumentException("[{$enum}::{$method}] must return a non-empty list of its cases.");
        }

        $typed = [];
        foreach ($cases as $case) {
            if (! $case instanceof $enum) {
                throw new InvalidArgumentException("[{$enum}::{$method}] must return a non-empty list of its cases.");
            }
            $typed[] = $case;
        }

        return $typed;
    }
}
