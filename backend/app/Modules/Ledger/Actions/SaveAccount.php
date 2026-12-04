<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\AccountInUse;
use App\Modules\Ledger\Support\AccountName;
use App\Modules\Ledger\Support\JournalAccountUsage;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Adds an account to the current school's chart ($account null) or changes one (design 3.11, 7.2: the chart is the
 * school's own once the template is applied). Needs ledger.setup.manage. Auditable writes `ledger.account.created`
 * and `.updated`.
 *
 * - The code is four digits (`code`, `ledger.account.code_invalid`), not taken in the school (`ledger.account.code_taken`,
 *   also when a concurrent save takes it first); the name is required (AccountName).
 * - The parent, when given, is a live group (not postable) of the same type, never the account itself or one under
 *   it (`parent`, `ledger.account.parent_invalid`).
 * - A new account is never a control account and has no system key, party kind or money kind: banks come from
 *   AddBankAccount, and the template's control accounts are the only ones.
 * - An account with journal lines changes only its name and cash flow activity (`type`, `ledger.account.in_use`),
 *   checked here before the database's own guard (ledger_accounts_posted) would refuse part of it.
 * - A money, control or system-key account, and one a mapping or a module uses (AccountInUse), keeps its type and
 *   postability (`type`, `ledger.account.in_use`): the CHECKs, the Poster and the modules that found it rely on them.
 *   A money account takes no cash flow activity (`activity`, `ledger.account.money_no_activity`).
 * - A group with accounts under it stays a group (`is_postable`) of its type (`type`), `ledger.account.has_children`.
 * - An archived account is restored before it is changed (`account`, `ledger.account.archived`).
 *
 * As ArchiveAccount, the checks run on the account's row re-read and locked FOR UPDATE (a posting in flight holds it
 * FOR SHARE, so its lines are seen), and the parent is held FOR SHARE, as RestoreAccount holds it.
 */
final readonly class SaveAccount
{
    public const string PERMISSION = 'ledger.setup.manage';

    private const string CODE_INDEX = 'ledger_accounts_school_id_code_unique';

    public function __construct(private CurrentSchool $current, private AccountInUse $inUse, private JournalAccountUsage $lines) {}

    public function handle(?LedgerAccount $account, string $code, string $name, AccountType $type, ?string $parentId, bool $isPostable, ?CashFlowActivity $activity): LedgerAccount
    {
        $this->current->require();
        AccessContext::require(self::PERMISSION);

        $code = trim($code);
        if (preg_match('/^\d{4}$/D', $code) !== 1) {
            throw new FieldError('code', 'ledger.account.code_invalid');
        }
        $name = AccountName::parse($name);
        $parentId = $parentId === null || trim($parentId) === '' ? null : trim($parentId);

        try {
            return Transactions::run(function () use ($account, $code, $name, $type, $parentId, $isPostable, $activity): LedgerAccount {
                $locked = $account === null ? null : LedgerAccount::query()->lockForUpdate()->findOrFail($account->id);

                if ($locked !== null) {
                    $this->checkChange($locked, $code, $type, $parentId, $isPostable, $activity);
                }

                $taken = LedgerAccount::query()->where('code', $code);
                if ($locked !== null) {
                    $taken->whereKeyNot($locked->id);
                }
                if ($taken->exists()) {
                    throw new FieldError('code', 'ledger.account.code_taken');
                }

                if ($parentId !== null) {
                    self::checkParent($parentId, $type, $locked?->id);
                }

                $saved = $locked ?? new LedgerAccount(['is_control' => false]);
                $saved->fill([
                    'code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'parent_id' => $parentId,
                    'is_postable' => $isPostable,
                    'cash_flow_activity' => $activity,
                ]);
                $saved->save();
                $account?->setRawAttributes($saved->getAttributes(), sync: true);

                return $saved;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw Violation::is($e, self::CODE_INDEX) ? new FieldError('code', 'ledger.account.code_taken') : $e;
        }
    }

    /** What a change to $locked may not do, in the order the refusals are given. */
    private function checkChange(LedgerAccount $locked, string $code, AccountType $type, ?string $parentId, bool $isPostable, ?CashFlowActivity $activity): void
    {
        if ($locked->archived_at !== null) {
            throw new FieldError('account', 'ledger.account.archived');
        }

        $keepsKind = $type === $locked->type && $isPostable === $locked->is_postable;

        if (! ($keepsKind && $code === $locked->code && $parentId === $locked->parent_id) && $this->lines->usesAccount($locked->id)) {
            throw new FieldError('type', 'ledger.account.in_use');
        }

        $fixedKind = $locked->money_kind !== null || $locked->is_control || $locked->system_key !== null;
        if (! $keepsKind && ($fixedKind || $this->inUse->check($locked->id))) {
            throw new FieldError('type', 'ledger.account.in_use');
        }

        if ($locked->money_kind !== null && $activity !== null) {
            throw new FieldError('activity', 'ledger.account.money_no_activity');
        }

        if (! $keepsKind && LedgerAccount::query()->where('parent_id', $locked->id)->exists()) {
            throw $isPostable !== $locked->is_postable
                ? new FieldError('is_postable', 'ledger.account.has_children')
                : new FieldError('type', 'ledger.account.has_children');
        }
    }

    /**
     * The parent is a live group of $type, held FOR SHARE until the save commits, and not $accountId or an account
     * under it.
     */
    private static function checkParent(string $parentId, AccountType $type, ?string $accountId): void
    {
        $invalid = new FieldError('parent', 'ledger.account.parent_invalid');

        $parent = Str::isUuid($parentId) ? LedgerAccount::query()->sharedLock()->find($parentId) : null;
        if ($parent === null || $parent->archived_at !== null || $parent->is_postable || $parent->type !== $type) {
            throw $invalid;
        }

        if ($accountId === null) {
            return;
        }

        // Up from the parent to the top: the account itself on the way would make a loop.
        $parents = [];
        foreach (LedgerAccount::query()->get(['id', 'parent_id']) as $row) {
            $parents[$row->id] = $row->parent_id;
        }
        for ($at = $parent->id, $steps = 0; $at !== null && $steps <= count($parents); $at = $parents[$at] ?? null, $steps++) {
            if ($at === $accountId) {
                throw $invalid;
            }
        }
    }
}
