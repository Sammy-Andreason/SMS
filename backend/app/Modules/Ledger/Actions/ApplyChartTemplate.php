<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Audit\AuditWriter;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Copies the standard school chart (Templates/school_standard.php, D36) into the current school's accounts and
 * mappings, all in one transaction, and writes `ledger.template.applied`. Once only: a school that has any account
 * or mapping already, from the template or by hand, is refused (`chart`, `ledger.chart.already_applied`). Two
 * applies at once meet at the unique (school_id, code) index, and the second is refused the same way.
 */
final class ApplyChartTemplate
{
    public const string TEMPLATE = 'school_standard';

    private const string CODE_INDEX = 'ledger_accounts_school_id_code_unique';

    private const string MAPPING_INDEX = 'ledger_account_mappings_school_id_mapping_key_unique';

    /** @var array{accounts: list<array{string, string, AccountType, string|null, bool, PartyKind|null, string|null, MoneyKind|null, CashFlowActivity|null}>, mappings: array<string, string>}|null the template, once read (fixed data) */
    private static ?array $template = null;

    public function __construct(private readonly CurrentSchool $current, private readonly AuditWriter $audit) {}

    public function handle(): void
    {
        $this->current->require();

        $template = self::template();

        try {
            Transactions::run(function () use ($template): void {
                if (LedgerAccount::query()->exists() || AccountMapping::query()->exists()) {
                    throw self::alreadyApplied();
                }

                $ids = []; // code => id; a parent is always written before its children
                foreach ($template['accounts'] as [$code, $name, $type, $parent, $postable, $party, $systemKey, $money, $flow]) {
                    $account = new LedgerAccount([
                        'code' => $code,
                        'name' => $name,
                        'type' => $type,
                        'parent_id' => $parent === null ? null : $ids[$parent],
                        'is_postable' => $postable,
                        'is_control' => $party !== null,
                        'party_kind' => $party,
                        'system_key' => $systemKey,
                        'money_kind' => $money,
                        'cash_flow_activity' => $flow,
                    ]);
                    $account->save();
                    $ids[$code] = $account->id;
                }

                foreach ($template['mappings'] as $key => $code) {
                    (new AccountMapping(['mapping_key' => $key, 'account_id' => $ids[$code]]))->save();
                }

                $this->audit->record('ledger.template.applied', after: [
                    'template' => self::TEMPLATE,
                    'accounts' => count($template['accounts']),
                    'mappings' => count($template['mappings']),
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Only the race this rests on; any other unique violation is a fault in the template, not "applied".
            throw Violation::is($e, self::CODE_INDEX, self::MAPPING_INDEX) ? self::alreadyApplied() : $e;
        }
    }

    /**
     * The template's rows, as its header documents them (Books setup shows them before they are applied), read once.
     *
     * @return array{accounts: list<array{string, string, AccountType, string|null, bool, PartyKind|null, string|null, MoneyKind|null, CashFlowActivity|null}>, mappings: array<string, string>}
     */
    public static function template(): array
    {
        if (self::$template === null) {
            /** @var array{accounts: list<array{string, string, AccountType, string|null, bool, PartyKind|null, string|null, MoneyKind|null, CashFlowActivity|null}>, mappings: array<string, string>} $template fixed reference data of this module, in the shape its header documents */
            $template = require __DIR__.'/../Templates/'.self::TEMPLATE.'.php';
            self::$template = $template;
        }

        return self::$template;
    }

    private static function alreadyApplied(): FieldError
    {
        return new FieldError('chart', 'ledger.chart.already_applied');
    }
}
