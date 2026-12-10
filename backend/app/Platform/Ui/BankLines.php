<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Money\Money;
use App\Platform\Ui\Contracts\BankLineMatch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;

/**
 * For a form opened from a bank statement line (a manifest's `bankLineLinks`, which add the line's id as `line`): after
 * its Save, the document matched to that line by the module that keeps statements, when one is bound (live test M4);
 * and before it, the line's bank, the only account the form records on (live re-test N6).
 */
final readonly class BankLines
{
    public function __construct(private Container $container) {}

    /** BankLineMatch::afterSave() when a line was given and a module binds it; otherwise null. */
    public function afterSave(string $lineId, string $sourceType, string $sourceId, CarbonImmutable $entryDate, Money $amount): ?BankLineMatched
    {
        if ($lineId === '' || ! $this->container->bound(BankLineMatch::class)) {
            return null;
        }

        return $this->container->make(BankLineMatch::class)->afterSave($lineId, $sourceType, $sourceId, $entryDate, $amount);
    }

    /** BankLineMatch::bankOf() when a line was given and a module binds it; otherwise null (any account may be chosen). */
    public function bankOf(string $lineId): ?string
    {
        if ($lineId === '' || ! $this->container->bound(BankLineMatch::class)) {
            return null;
        }

        return $this->container->make(BankLineMatch::class)->bankOf($lineId);
    }
}
