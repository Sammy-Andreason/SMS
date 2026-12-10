<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Concerns;

use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Support\BankingAccounts;
use App\Modules\Banking\Support\MatchFromForm;
use App\Modules\Banking\Support\ReconcileLines;
use App\Platform\Money\Money;
use App\Platform\Ui\BankLineSave;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * A Banking form opened from a statement line by the Reconcile screen's "Create the missing entry" (plan F3b): the
 * bank charge or interest form and the transfer form. The query's `line` names the line; it is taken only when the
 * line may still be matched by the signed-in user (ReconcileLines::openLine(): a live bank's line with something
 * left, no stale match, banking.reconcile held), else forgotten, and the form fills itself from the line as loaded,
 * never from the query. After the form's own Save the new document's entry on the bank is matched to the line
 * (Support\MatchFromForm, the one rule, which Fees' and Payables' forms reach through the Platform's BankLineMatch),
 * and the Reconcile screen opens again saying so.
 */
trait CreatesFromBankLine
{
    /** The statement line the form was opened from, '' for none. */
    #[Locked]
    #[Url]
    public string $line = '';

    /**
     * The line the form was opened from, if it may still be matched: the form fills itself from it ($fill gets the
     * line, what is left of it and its bank's ledger account id). Otherwise `line` is forgotten.
     *
     * @param  callable(BankStatementLine, Money, string): void  $fill
     */
    protected function fillFromLine(callable $fill): void
    {
        $open = $this->line === '' ? null : app(ReconcileLines::class)->openLine($this->line, app(BankingAccounts::class)->banks());
        if ($open === null) {
            $this->line = '';

            return;
        }
        $fill($open['line'], $open['left'], $open['bank']);
    }

    /**
     * After the Save of the document $sourceType $sourceId (its amount $amount, entered on $entryDate): the Reconcile
     * screen, saying what the match did. The Action matched it under its lock when it was given the line ($save, live
     * re-test N9); otherwise (the transfer, or a double submit of a document recorded before) its entry on the bank is
     * matched to the line now. When the form was not opened from a line, shows $saved on $route.
     */
    protected function finishFromLine(string $saved, string $route, string $sourceType, string $sourceId, CarbonImmutable $entryDate, Money $amount, ?BankLineSave $save = null): void
    {
        if ($save?->matched !== null) {
            $this->finishSave($save->matched->status, $save->matched->route, $save->matched->parameters);

            return;
        }
        $line = $this->line === '' ? null : BankStatementLine::query()->find($this->line);
        if ($line === null) {
            $this->finishSave($saved, $route);

            return;
        }

        $done = app(MatchFromForm::class)->match($line, $sourceType, $sourceId, $entryDate, $amount);
        $this->finishSave($done->status, $done->route, $done->parameters);
    }
}
