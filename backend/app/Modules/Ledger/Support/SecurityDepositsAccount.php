<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\Log;

/**
 * Gives the current school its account for the students' security deposits (pilot plan B2.1): the mapping
 * `fees.deposit` on a student control liability, and `fees.deposit_kept` on an income account of its own (N6, R46).
 * The standard template has both since B2.1 (2400 "Security deposits held", 4295 "Deposits kept for damages"); a
 * school from before it is converted here, by the migration make_2400_the_students_security_deposits and by
 * `ledger:security-deposits`.
 *
 * Everything through the models, so each change is audited (`ledger.account.*`, `ledger.account_mapping.*`), in one
 * transaction, with the school's 2400 held FOR UPDATE first, so two runs at once queue. Idempotent: a school that has
 * a `fees.deposit` mapping is done, and only its kept account is seen to.
 */
final readonly class SecurityDepositsAccount
{
    public const string HELD = 'fees.deposit';

    public const string KEPT = 'fees.deposit_kept';

    /** Why convert() left a school alone. */
    public const string NO_CHART = 'no_chart';

    public const string NO_2400 = 'no_2400';

    public const string NOT_A_PLAIN_LIABILITY = 'not_a_plain_liability';

    public const string HAS_LINES = 'has_lines';

    /** 2400 is what another mapping key points at already (review F1): made a student control account, it would break that key's postings. */
    public const string MAPPED_ELSEWHERE = 'mapped_elsewhere';

    /** The school's `fees.deposit` shares its account with another mapping key (review F2 b): not done, and left for the accountant to correct. */
    public const string HELD_SHARED = 'held_shared';

    /** The reasons convert() answers for which the school gets an account of its own instead (addSeparate(), review F2 c). */
    public const array SEPARATE_WHEN = [self::NO_2400, self::NOT_A_PLAIN_LIABILITY, self::MAPPED_ELSEWHERE, self::HAS_LINES];

    /** Why ensureKeptAccount() added no account. */
    public const string NO_KEPT_GROUP = 'no_4200_group';

    public const string NO_KEPT_CODE = 'no_free_code';

    private const string CODE = '2400';

    private const string NAME = 'Security deposits held';

    /** The template's name for 2400 before B2.1: renamed only while the school kept it. */
    private const string OLD_NAME = 'Refundable deposits held';

    private const string KEPT_NAME = 'Deposits kept for damages';

    private const string KEPT_GROUP = '4200';

    public function __construct(private CurrentSchool $current, private JournalAccountUsage $lines) {}

    /**
     * Makes the school's 2400 the students' security deposits: a student control account (named "Security deposits
     * held" while it still has the template's old name), `fees.deposit` on it, and the kept account. Null when done,
     * or done already (a `fees.deposit` on an account no other mapping key points at); otherwise why it left the school
     * alone, changing nothing: its `fees.deposit` shares its account with another key, no chart, no 2400, a 2400 that
     * is not a plain postable liability (archived, a group, another type, or carrying a party or system key already),
     * a 2400 another mapping key points at, or a 2400 with journal lines (the account trigger refuses the change, and a
     * reversal adds lines, R24).
     */
    public function convert(): ?string
    {
        $this->current->require();

        return Transactions::run(function (): ?string {
            $account = LedgerAccount::query()->where('code', self::CODE)->lockForUpdate()->first();

            $held = $this->held();
            if ($held !== null) {
                if (self::mappedByAnotherKey($held->id)) {
                    return self::HELD_SHARED;
                }
                $this->ensureKeptAccount();

                return null;
            }

            if ($account === null) {
                return LedgerAccount::query()->exists() ? self::NO_2400 : self::NO_CHART;
            }

            if ($account->archived_at !== null || ! $account->is_postable || $account->type !== AccountType::Liability
                || $account->is_control || $account->party_kind !== null || $account->system_key !== null || $account->money_kind !== null) {
                return self::NOT_A_PLAIN_LIABILITY;
            }

            if (self::mappedByAnotherKey($account->id)) {
                return self::MAPPED_ELSEWHERE;
            }

            if ($this->lines->usesAccount($account->id)) {
                return self::HAS_LINES;
            }

            $account->is_control = true;
            $account->party_kind = PartyKind::Student;
            if ($account->name === self::OLD_NAME) {
                $account->name = self::NAME;
            }
            $account->save();

            (new AccountMapping(['mapping_key' => self::HELD, 'account_id' => $account->id]))->save();
            $this->ensureKeptAccount();

            return null;
        });
    }

    /**
     * For a school convert() cannot convert but that has a chart (SEPARATE_WHEN: no 2400, one that is no plain liability
     * or another key's, or one with lines): an account of its own, "Security deposits
     * held", a postable student control liability at the first free code of 2410 to 2499, with `fees.deposit` on it
     * and the kept account. 2400 and its figure are not touched. A school that has `fees.deposit` already gets the
     * account it points at, unchanged. None of the codes free: `account`, `ledger.security_deposits.no_free_code`.
     */
    public function addSeparate(): LedgerAccount
    {
        $this->current->require();

        return Transactions::run(function (): LedgerAccount {
            LedgerAccount::query()->where('code', self::CODE)->lockForUpdate()->first();

            $held = $this->held();
            if ($held !== null) {
                $this->ensureKeptAccount();

                return $held;
            }

            $code = self::firstFree(2410, 2499) ?? throw new FieldError('account', 'ledger.security_deposits.no_free_code');
            $account = new LedgerAccount([
                'code' => $code,
                'name' => self::NAME,
                'type' => AccountType::Liability,
                'parent_id' => null,
                'is_postable' => true,
                'is_control' => true,
                'party_kind' => PartyKind::Student,
                'cash_flow_activity' => CashFlowActivity::Operating,
            ]);
            $account->save();

            (new AccountMapping(['mapping_key' => self::HELD, 'account_id' => $account->id]))->save();
            $this->ensureKeptAccount();

            return $account;
        });
    }

    /**
     * The account `fees.deposit_kept` points at; where the school has no such mapping, an income account "Deposits
     * kept for damages" added under its 4200 group (a live income group) at the first free code of 4295 to 4299, and
     * mapped. With no such group, or none of the codes free, none is added and a warning is logged: a release with a
     * damages part is then refused until the accountant maps the key on the Mappings screen. In the caller's
     * transaction.
     */
    public function ensureKeptAccount(): ?LedgerAccount
    {
        $kept = $this->kept();
        if ($kept !== null) {
            return $kept;
        }

        $group = LedgerAccount::query()->where('code', self::KEPT_GROUP)->sharedLock()->first();
        if ($group === null || $group->archived_at !== null || $group->is_postable || $group->type !== AccountType::Income) {
            return $this->noKeptAccount(self::NO_KEPT_GROUP);
        }

        $code = self::firstFree(4295, 4299);
        if ($code === null) {
            return $this->noKeptAccount(self::NO_KEPT_CODE);
        }

        $account = new LedgerAccount([
            'code' => $code,
            'name' => self::KEPT_NAME,
            'type' => AccountType::Income,
            'parent_id' => $group->id,
            'is_postable' => true,
            'cash_flow_activity' => CashFlowActivity::Operating,
        ]);
        $account->save();
        (new AccountMapping(['mapping_key' => self::KEPT, 'account_id' => $account->id]))->save();

        return $account;
    }

    /** The account `fees.deposit` points at in the current school, or null. */
    public function held(): ?LedgerAccount
    {
        return AccountMapping::query()->where('mapping_key', self::HELD)->with('account')->first()?->account;
    }

    /** The account `fees.deposit_kept` points at in the current school, or null. */
    public function kept(): ?LedgerAccount
    {
        return AccountMapping::query()->where('mapping_key', self::KEPT)->with('account')->first()?->account;
    }

    private function noKeptAccount(string $reason): null
    {
        Log::warning('ledger.security_deposits.no_kept_account', ['school' => $this->current->require()->slug, 'reason' => $reason]);

        return null;
    }

    /** Whether a mapping key other than `fees.deposit` points at $accountId. */
    private static function mappedByAnotherKey(string $accountId): bool
    {
        return AccountMapping::query()->where('account_id', $accountId)->where('mapping_key', '<>', self::HELD)->exists();
    }

    /** The first code from $from to $to that no account of the school has, archived or not. */
    private static function firstFree(int $from, int $to): ?string
    {
        $codes = array_map(strval(...), range($from, $to));
        $taken = LedgerAccount::query()->whereIn('code', $codes)->get(['code'])->map(fn (LedgerAccount $account): string => $account->code)->all();

        return array_values(array_diff($codes, $taken))[0] ?? null;
    }
}
