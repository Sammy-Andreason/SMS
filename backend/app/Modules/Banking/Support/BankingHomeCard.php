<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Queries\MatchReads;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Contracts\HomeCard;

/**
 * The accountant's banking home card (design 6.2; plan F4, M16): how many statement lines of the live banks are not
 * yet matched, and how many proposed matches wait to be confirmed, each linking to the Reconcile screen. For whoever
 * reconciles (banking.reconcile). Two counts in the database; it never reads a bank's matches through the stale check.
 */
final readonly class BankingHomeCard implements HomeCard
{
    public function __construct(private CurrentSchool $school, private BankingAccounts $accounts, private MatchReads $reads) {}

    public function title(): string
    {
        return (string) __('banking.home.title');
    }

    public function permission(): string
    {
        return BankingPermission::RECONCILE;
    }

    public function items(AccessContext $access): array
    {
        $url = route('banking.reconcile.index', ['school' => $this->school->require()]);
        $banks = BankAccount::query()->whereIn('ledger_account_id', array_keys($this->accounts->banks()))->get();
        $unmatched = 0;
        foreach ($banks as $bank) {
            $unmatched += $this->reads->unmatchedCount($bank);
        }
        $proposed = BankMatch::query()->whereIn('bank_account_id', $banks->modelKeys())->whereNull('voided_at')->where('status', MatchStatus::Proposed->value)->count();

        return [
            ['label' => (string) __('banking.home.unmatched'), 'count' => $unmatched, 'url' => $url],
            ['label' => (string) __('banking.home.proposed'), 'count' => $proposed, 'url' => $url],
        ];
    }
}
