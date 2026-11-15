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
 *
 * @phpstan-type TemplateAccount array{code: string, name: string, type: AccountType, parent: string|null, is_postable: bool, is_control: bool, party_kind: PartyKind|null, system_key: string|null, money_kind: MoneyKind|null, cash_flow_activity: CashFlowActivity|null}
 * @phpstan-type TemplateRow array{0: string, 1: string, 2: AccountType, 3: string|null, 4: bool, 5: PartyKind|null, 6: string|null, 7: MoneyKind|null, 8: CashFlowActivity|null}
 * @phpstan-type Template array{accounts: list<TemplateAccount>, mappings: array<string, string>}
 */
final readonly class ApplyChartTemplate
{
    public const string TEMPLATE = 'school_standard';

    private const string CODE_INDEX = 'ledger_accounts_school_id_code_unique';

    private const string MAPPING_INDEX = 'ledger_account_mappings_school_id_mapping_key_unique';

    public function __construct(private CurrentSchool $current, private AuditWriter $audit) {}

    public function handle(): void
    {
        $this->current->require();
        $template = self::template();

        try {
            Transactions::run(function () use ($template): void {
                if (LedgerAccount::query()->exists() || AccountMapping::query()->exists()) {
                    throw new FieldError('chart', 'ledger.chart.already_applied');
                }

                /** @var array<string, string> $ids code => id */
                $ids = [];
                foreach ($template['accounts'] as $row) {
                    $parent = $row['parent'];
                    unset($row['parent']);

                    $account = new LedgerAccount([...$row, 'parent_id' => $parent === null ? null : $ids[$parent]]);
                    $account->save();
                    $ids[$account->code] = $account->id;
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
            if (Violation::is($e, self::CODE_INDEX, self::MAPPING_INDEX)) {
                throw new FieldError('chart', 'ledger.chart.already_applied');
            }

            throw $e;
        }
    }

    /**
     * The template's accounts, parents before children, and its mappings (key => account code).
     *
     * @return Template
     */
    public static function template(): array
    {
        /** @var array{accounts: list<TemplateRow>, mappings: array<string, string>} $template fixed reference data of this module, in its documented shape */
        $template = require __DIR__.'/../Templates/'.self::TEMPLATE.'.php';

        $accounts = [];
        foreach ($template['accounts'] as [$code, $name, $type, $parent, $postable, $party, $systemKey, $money, $flow]) {
            $accounts[] = [
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'parent' => $parent,
                'is_postable' => $postable,
                'is_control' => $party !== null,
                'party_kind' => $party,
                'system_key' => $systemKey,
                'money_kind' => $money,
                'cash_flow_activity' => $flow,
            ];
        }

        return ['accounts' => $accounts, 'mappings' => $template['mappings']];
    }
}
