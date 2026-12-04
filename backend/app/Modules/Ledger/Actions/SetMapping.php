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
 *   (`account`, `ledger.mapping.account_invalid`): `fees.receivable` stays a student control asset.
 * - Refused once the account it points at now has journal lines (`account`, `ledger.mapping.in_use`), checked here
 *   before the database's own guard (ledger_account_mappings_posted).
 *
 * The mapping row is locked FOR UPDATE, then its current account FOR UPDATE before its lines are looked for (a
 * posting in flight holds it FOR SHARE, so its lines are seen), then the new account FOR SHARE so an archive cannot
 * cross the change. Setting a key to the account it has already changes nothing.
 */
final readonly class SetMapping
{
    public function __construct(private CurrentSchool $current, private JournalAccountUsage $lines) {}

    public function handle(string $mappingKey, string $accountId): AccountMapping
    {
        $this->current->require();
        AccessContext::require(SaveAccount::PERMISSION);

        [$type, $partyKind] = self::templateRow($mappingKey) ?? throw new FieldError('mapping', 'ledger.mapping.unknown');

        return Transactions::run(function () use ($mappingKey, $accountId, $type, $partyKind): AccountMapping {
            $mapping = AccountMapping::query()->where('mapping_key', $mappingKey)->lockForUpdate()->first();

            if ($mapping !== null && $mapping->account_id === $accountId) {
                return $mapping;
            }

            if ($mapping !== null) {
                LedgerAccount::query()->lockForUpdate()->findOrFail($mapping->account_id);
                if ($this->lines->usesAccount($mapping->account_id)) {
                    throw new FieldError('account', 'ledger.mapping.in_use');
                }
            }

            $account = Str::isUuid($accountId) ? LedgerAccount::query()->postable()->sharedLock()->find($accountId) : null;
            if ($account === null || $account->type !== $type || $account->party_kind !== $partyKind) {
                throw new FieldError('account', 'ledger.mapping.account_invalid');
            }

            $mapping ??= new AccountMapping(['mapping_key' => $mappingKey]);
            $mapping->account_id = $account->id;
            $mapping->save();

            return $mapping;
        });
    }

    /**
     * The keys the template declares, each with the type and party kind of the account it maps it to: what any
     * account the key points at must be.
     *
     * @return array<string, array{AccountType, PartyKind|null}>
     */
    public static function keys(): array
    {
        $template = ApplyChartTemplate::template();
        $byCode = [];
        foreach ($template['accounts'] as [$code, , $type, , , $party]) {
            $byCode[$code] = [$type, $party];
        }

        $keys = [];
        foreach ($template['mappings'] as $key => $code) {
            $keys[$key] = $byCode[$code];
        }

        return $keys;
    }

    /** @return array{AccountType, PartyKind|null}|null */
    private static function templateRow(string $mappingKey): ?array
    {
        return self::keys()[$mappingKey] ?? null;
    }
}
