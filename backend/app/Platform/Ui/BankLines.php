<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Contracts\BankLineMatch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;

/**
 * For a form opened from a bank statement line (a manifest's `bankLineLinks`, which add the line's id as `line`): after
 * its Save, the document matched to that line by the module that keeps statements, when one is bound (live test M4);
 * and before it, the line's bank, the only account the form records on (live re-test N6). The recording Action holds
 * the line and matches it in its own transaction (hold(), match(); live re-test N9), so a line is recorded from once;
 * a form opened from a line matched already says so (done()).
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

    /**
     * BankLineMatch::hold() for $save, inside the recording Action's transaction (live re-test N9): the line's bank,
     * kept on $save, or null for no save, no line or no module bound (a plain save). A line matched or set aside already
     * is refused there.
     */
    public function hold(?BankLineSave $save): ?string
    {
        if ($save === null || $save->lineId === '' || ! $this->container->bound(BankLineMatch::class)) {
            return null;
        }

        return $save->bank = $this->container->make(BankLineMatch::class)->hold($save->lineId);
    }

    /**
     * Once the Action held $save's line (hold()) and posted its document $sourceType $sourceId: the match, made in the
     * same transaction, and what to say, kept on $save. Nothing for a save whose line was not held.
     */
    public function match(?BankLineSave $save, string $sourceType, string $sourceId, CarbonImmutable $entryDate, Money $amount): void
    {
        if ($save?->bank === null) {
            return;
        }

        $save->matched = $this->afterSave($save->lineId, $sourceType, $sourceId, $entryDate, $amount);
    }

    /** BankLineMatch::done() as the address of the screen to go back to, when a line was given and a module binds it. */
    public function done(string $lineId): ?string
    {
        if ($lineId === '' || ! $this->container->bound(BankLineMatch::class)) {
            return null;
        }
        $done = $this->container->make(BankLineMatch::class)->done($lineId);

        return $done === null ? null : route($done->route, ['school' => app(CurrentSchool::class)->require(), ...$done->parameters]);
    }
}
