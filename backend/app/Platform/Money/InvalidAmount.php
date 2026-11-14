<?php

declare(strict_types=1);

namespace App\Platform\Money;

use DomainException;

/**
 * An amount that is not money here: typed text Money::parse cannot read, or a negative result or input where
 * only a non-negative amount makes sense. The message never echoes what was typed.
 */
final class InvalidAmount extends DomainException
{
    public static function typed(): self
    {
        return new self('The typed amount is not an amount in ngultrum with at most two decimals.');
    }

    public static function negative(string $operation): self
    {
        return new self("{$operation} needs an amount that is not negative.");
    }
}
