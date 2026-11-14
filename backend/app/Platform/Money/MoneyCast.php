<?php

declare(strict_types=1);

namespace App\Platform\Money;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * A bigint chhetrum column as Money (`'amount' => MoneyCast::class`). Only a Money (or null) is written: a bare
 * number would leave the unit to a guess.
 *
 * @implements CastsAttributes<Money|null, mixed>
 */
final class MoneyCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        return match (true) {
            $value === null => null,
            is_int($value) => Money::chhetrum($value),
            is_string($value) && preg_match('/^-?\d+$/', $value) === 1 && (string) (int) $value === $value => Money::chhetrum((int) $value),
            default => throw new UnexpectedValueException("The column [{$key}] does not hold whole chhetrum."),
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        return match (true) {
            $value === null => null,
            $value instanceof Money => $value->chhetrum,
            default => throw new InvalidArgumentException("The column [{$key}] takes a Money."),
        };
    }
}
