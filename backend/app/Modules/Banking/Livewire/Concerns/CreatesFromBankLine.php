<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Concerns;

use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Support\BankingAccounts;
use App\Modules\Banking\Support\ReconcileLines;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * A Banking form opened from a statement line by the Reconcile screen's "Create the missing entry" (plan F3b): the
 * bank charge or interest form and the transfer form. The query's `line` names the line; it is taken only when the
 * line may still be matched by the signed-in user (ReconcileLines::openLine(): a live bank's line with something
 * left, no stale match, banking.reconcile held), else forgotten, and the form fills itself from the line as loaded,
 * never from the query. After the form's own Save the new document's entry on the bank is matched to the line by hand
 * (MatchByHand), for the smaller of what is left of each, saying how much of the line is still to match when that is
 * less than the line (the clerk changed the amount); a refusal there, the permission to match included (taken away
 * since the form opened), leaves the document recorded and says why it was not matched. A double submit whose match
 * already stands counts as matched; a proposal standing on the pair is said to wait for confirming (F3b review M3).
 * Either way the Reconcile screen opens again.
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
     * After the Save of the document $sourceType $sourceId (its amount $amount, entered on $entryDate): matches its
     * entry on the bank to the line and opens the Reconcile screen, saying so; or, when the form was not opened from
     * a line, shows $saved on $route.
     */
    protected function finishFromLine(string $saved, string $route, string $sourceType, string $sourceId, CarbonImmutable $entryDate, Money $amount): void
    {
        $line = $this->line === '' ? null : BankStatementLine::query()->find($this->line);
        if ($line === null) {
            $this->finishSave($saved, $route);

            return;
        }

        try {
            $entry = app(ReconcileLines::class)->newEntry($line, $sourceType, $sourceId, $entryDate)
                ?? throw new FieldError('entries', 'banking.match.not_matchable');
            $left = $entry['lineLeft']->minusAllowingNegative($entry['share']);
            $status = match (true) {
                $entry['standing'] === MatchStatus::Proposed => __('banking.reconcile.created_proposed', ['amount' => $amount->format()]),
                $entry['standing'] === MatchStatus::Confirmed => __('banking.reconcile.created_matched', ['amount' => $amount->format()]),
                $left->isPositive() => __('banking.reconcile.created_matched_part', ['amount' => $amount->format(), 'left' => $left->format()]),
                default => __('banking.reconcile.created_matched', ['amount' => $amount->format()]),
            };
            if ($entry['standing'] === null) {
                app(MatchByHand::class)->handle($line, [$entry['id'] => $entry['share']]);
            }
        } catch (FieldError $e) {
            $status = __('banking.reconcile.created_not_matched', ['amount' => $amount->format(), 'reason' => $e->message()]);
        } catch (AuthorizationException) {
            $status = __('banking.reconcile.created_not_matched', ['amount' => $amount->format(), 'reason' => __('banking.reconcile.may_not_match')]);
        }
        $this->finishSave($status, 'banking.reconcile', ['account' => $line->bank_account_id]);
    }
}
