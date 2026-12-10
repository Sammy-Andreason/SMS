<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Banking\Actions\EnsureBankAccounts;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankStatementLine;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\BankLineMatched;
use App\Platform\Ui\Contracts\BankLineMatch;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * A document recorded by a form opened from a statement line matched to that line (plan F3b; live test M4): Banking's
 * own forms (Concerns\CreatesFromBankLine) and, through the Platform's BankLineMatch, Fees' Record payment and
 * Payables' Pay bills. The document's entry on the line's bank is matched by hand (MatchByHand, which checks
 * banking.reconcile itself) for the smaller of what is left of each, saying how much of the line is still to match when
 * that is less than the line, or how much of the document is not matched yet when it is more (review minor 2); a
 * document with no entry on the line's bank, on its side, is not matched and the message says where it is instead (the
 * other bank's Reconcile screen; live re-test N1); a refusal leaves the document recorded and says why it was not matched. A double submit
 * whose match already stands counts as matched; a proposal standing on the pair is said to wait for confirming (F3b
 * review M3). Either way the Reconcile screen of the line's bank opens next.
 *
 * The recording Action holds the line first (hold(), in its transaction: the bank locked, a line matched or set aside
 * already refused) and asks afterSave() under that lock (live re-test N9), so one line is recorded from once.
 */
final readonly class MatchFromForm implements BankLineMatch
{
    public function __construct(private ReconcileLines $lines, private BankingAccounts $accounts, private SchoolModules $modules, private EnsureBankAccounts $details) {}

    public function afterSave(string $lineId, string $sourceType, string $sourceId, CarbonImmutable $entryDate, Money $amount): ?BankLineMatched
    {
        // Only a line the signed-in person may still match here (Banking on, banking.reconcile held, a live bank, something left).
        $open = $this->modules->isOn('banking') ? $this->lines->openLine($lineId, $this->accounts->banks()) : null;

        return $open === null ? null : $this->match($open['line'], $sourceType, $sourceId, $entryDate, $amount);
    }

    public function bankOf(string $lineId): ?string
    {
        $open = $this->modules->isOn('banking') ? $this->lines->openLine($lineId, $this->accounts->banks()) : null;

        return $open['bank'] ?? null;
    }

    public function hold(string $lineId): ?string
    {
        $banks = $this->modules->isOn('banking') ? $this->accounts->banks() : [];
        $line = $this->lines->lineOf($lineId, $banks);
        if ($line === null) {
            return null;
        }
        // Lock order step 5, the lock every match takes (MatchByHand, the matcher, a set-aside): held until the caller's
        // document is posted and matched, so a second save from the line waits here and then finds it matched.
        $this->details->lockOne($line['bank']->ledger_account_id);
        if ($this->lines->doneLine($lineId, $banks) !== null) {
            throw new FieldError('form', 'ui.bank_line.done');
        }

        return $this->bankOf($lineId);
    }

    public function done(string $lineId): ?BankLineMatched
    {
        $line = $this->modules->isOn('banking') ? $this->lines->doneLine($lineId, $this->accounts->banks()) : null;

        return $line === null ? null : new BankLineMatched((string) __('ui.bank_line.done'), 'banking.reconcile', ['account' => $line->bank_account_id]);
    }

    /** $line matched to the entry on its bank of the document $sourceType $sourceId; what to say, on its bank's Reconcile screen. */
    public function match(BankStatementLine $line, string $sourceType, string $sourceId, CarbonImmutable $entryDate, Money $amount): BankLineMatched
    {
        try {
            $entry = $this->lines->newEntry($line, $sourceType, $sourceId, $entryDate);
            if ($entry === null) {
                // Not on this bank (live re-test N1): it cannot be matched here by hand, so say where it is instead.
                $other = $this->lines->otherBankOf($line, $sourceType, $sourceId, $entryDate, $this->accounts->banks());

                return new BankLineMatched((string) ($other === null
                    ? __('banking.reconcile.created_not_on_bank', ['amount' => $amount->format()])
                    : __('banking.reconcile.created_on_other_bank', ['amount' => $amount->format(), 'bank' => $other])), 'banking.reconcile', ['account' => $line->bank_account_id]);
            }
            $left = $entry['lineLeft']->minusAllowingNegative($entry['share']);
            $entryLeft = $entry['entryLeft']->minusAllowingNegative($entry['share']);
            $status = match (true) {
                $entry['standing'] === MatchStatus::Proposed => __('banking.reconcile.created_proposed', ['amount' => $amount->format()]),
                $entry['standing'] === MatchStatus::Confirmed => __('banking.reconcile.created_matched', ['amount' => $amount->format()]),
                $left->isPositive() => __('banking.reconcile.created_matched_part', ['amount' => $amount->format(), 'left' => $left->format()]),
                $entryLeft->isPositive() => __('banking.reconcile.created_matched_entry_part', ['amount' => $amount->format(), 'matched' => $entry['share']->format(), 'left' => $entryLeft->format()]),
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

        return new BankLineMatched((string) $status, 'banking.reconcile', ['account' => $line->bank_account_id]);
    }
}
