<?php

declare(strict_types=1);

namespace Tests\Fixtures\Actions;

use App\Platform\Http\FieldError;
use App\Platform\Money\Money;

/** Stands in for a module Action that takes an amount: it refuses zero, as a payment would. */
final class RecordFixtureAmount
{
    /** @var list<Money> */
    public array $saved = [];

    /** @var list<Money|null> */
    public array $optional = [];

    public function handle(Money $amount): void
    {
        if ($amount->isZero()) {
            throw new FieldError('amount', 'school.forbidden');
        }

        $this->saved[] = $amount;
    }

    public function optional(?Money $amount): void
    {
        $this->optional[] = $amount;
    }
}
