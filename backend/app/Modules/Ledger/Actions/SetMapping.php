<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\JournalAccountUsage;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Str;

/**
 * Points a mapping key at another account of the current school's chart (design 3.11, 7.2). Needs
 * ledger.setup.manage. Auditable writes `ledger.account_mapping.updated` (or `.created` for a key the school has no
 * row for).
 *
 * - Only a key the chart template declares (`mapping`, `ledger.mapping.unknown`).
 * - The account is live, postable, and of the type and party kind of the account the template maps the key to
 *   (`account`, `ledger.mapping.account_invalid`): `fees.receivable` stays a student control asset. An account with
 *   a system key is refused too, unless it has the system key of the template's own account for the key: another
 *   module finds it by that key (`ledger.opening_equity` never points at 3100 Accumulated surplus, nor
 *   `banking.interest` at a fee head's income account).
 * - Refused once the account it points at now has journal lines (`account`, `ledger.mapping.in_use`), checked here
 *   before the database's own guard (ledger_account_mappings_posted).
 * - A key whose account carries a party kind (a control account kept per student or per supplier: `fees.receivable`,
 *   `fees.advance`, `fees.deposit`, `payables.payable`) never points at an account another such key points at,
 *   whether or not that account has lines (`account`, `ledger.mapping.account_shared`, naming the other key): two
 *   per-party balances in one control account would break both ties (pilot plan R79, C-6; ruling R85).
 *
 * The mapping row is locked FOR UPDATE; then the two accounts in id order (so two re-mappings that swap accounts
 * cannot deadlock): the current one FOR UPDATE, before its lines are looked for (a posting in flight holds it FOR
 * SHARE, so its lines are seen), and the new one FOR SHARE, so an archive cannot cross the change; FOR UPDATE for a
 * per-party key, so two such keys moved onto one account at once queue there and the second sees the first. Setting
 * a key to the account it has already changes nothing.
 */
final class SetMapping
{
    /** @var array<string, array{AccountType, PartyKind|null, string|null}>|null the keys, once read (fixed data) */
    private static ?array $keys = null;

    public function __construct(private readonly CurrentSchool $current, private readonly JournalAccountUsage $lines) {}

    public function handle(string $mappingKey, string $accountId): AccountMapping
    {
        $this->current->require();
        AccessContext::require(SaveAccount::PERMISSION);

        [$type, $partyKind, $systemKey] = self::keys()[$mappingKey] ?? throw new FieldError('mapping', 'ledger.mapping.unknown');

        return Transactions::run(function () use ($mappingKey, $accountId, $type, $partyKind, $systemKey): AccountMapping {
            $mapping = AccountMapping::query()->where('mapping_key', $mappingKey)->lockForUpdate()->first();

            if ($mapping !== null && $mapping->account_id === $accountId) {
                return $mapping;
            }

            $current = $mapping?->account_id;
            $ids = array_values(array_filter([$current, Str::isUuid($accountId) ? $accountId : null]));
            sort($ids);
            $account = null;
            foreach ($ids as $id) {
                if ($id === $current) {
                    LedgerAccount::query()->lockForUpdate()->findOrFail($id);
                } elseif ($partyKind !== null) {
                    $account = LedgerAccount::query()->lockForUpdate()->find($id);
                } else {
                    $account = LedgerAccount::query()->sharedLock()->find($id);
                }
            }

            if ($current !== null && $this->lines->usesAccount($current)) {
                throw new FieldError('account', 'ledger.mapping.in_use');
            }

            if ($account === null || ! self::fits($account, $type, $partyKind, $systemKey)) {
                throw new FieldError('account', 'ledger.mapping.account_invalid');
            }

            $other = $partyKind === null ? null : self::sharedWith($mappingKey, $account->id);
            if ($other !== null) {
                throw new FieldError('account', 'ledger.mapping.account_shared', ['key' => __('ledger.mapping_key.'.$other)]);
            }

            $mapping ??= new AccountMapping(['mapping_key' => $mappingKey]);
            $mapping->account_id = $account->id;
            $mapping->save();

            return $mapping;
        });
    }

    /**
     * Whether $account may be what a key of $type, $partyKind and the template account's $systemKey points at: live,
     * postable, of that type and party kind, and with no other system key. Mappings offers only these.
     */
    public static function fits(LedgerAccount $account, AccountType $type, ?PartyKind $partyKind, ?string $systemKey): bool
    {
        return $account->archived_at === null && $account->is_postable && $account->type === $type && $account->party_kind === $partyKind
            && ($account->system_key === null || $account->system_key === $systemKey);
    }

    /**
     * The other per-party key (one whose template account has a party kind) that points at $accountId in the current
     * school, or null: what a per-party key $mappingKey may not share (handle(); Mappings leaves such accounts out).
     */
    public static function sharedWith(string $mappingKey, string $accountId): ?string
    {
        $perParty = array_keys(array_filter(self::keys(), fn (array $key): bool => $key[1] !== null));
        $other = AccountMapping::query()->where('account_id', $accountId)->where('mapping_key', '<>', $mappingKey)
            ->whereIn('mapping_key', $perParty)->orderBy('mapping_key')->value('mapping_key');

        return is_string($other) ? $other : null;
    }

    /**
     * The keys the template declares, each with the type, party kind and system key of the account it maps it to:
     * what any account the key points at must be (fits()). Read once (fixed data).
     *
     * @return array<string, array{AccountType, PartyKind|null, string|null}>
     */
    public static function keys(): array
    {
        if (self::$keys !== null) {
            return self::$keys;
        }

        $template = ApplyChartTemplate::template();
        $byCode = [];
        foreach ($template['accounts'] as [$code, , $type, , , $party, $systemKey]) {
            $byCode[$code] = [$type, $party, $systemKey];
        }

        $keys = [];
        foreach ($template['mappings'] as $key => $code) {
            $keys[$key] = $byCode[$code];
        }

        return self::$keys = $keys;
    }
}
