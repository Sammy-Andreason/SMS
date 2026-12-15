<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Modules\Ledger\Actions\SaveAccount;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Models\LedgerAccount;
use LogicException;

/**
 * The pilot school's own accounts, on top of the standard chart: the expense headings its accountant sent on
 * 15 December 2026 (docs/accountant-answers-2026-12-15.md). Her sections A to D and F are expense accounts under the
 * group each belongs to; her section E (capital expenditure) is fixed assets, not expenses. Run as the school's
 * accountant, in the school, through SaveAccount, after Books setup and before anything posts.
 *
 * A stand-in until her full list arrives from Tally: replace ADDED and RENAMED with it then. Left out on purpose:
 * her "Contingent (S.D)" (unclear), her loan repayment (the standard 2500 Loans) and her furniture and equipment (the
 * standard 1510). Her portable volleyball court belongs in Sports equipment.
 */
final class PilotChart
{
    /**
     * The accounts added, each [code, name, type, parent group's code, postable]. A group comes before the accounts
     * under it. The codes are free ones in the standard chart; where the tens ran out, one sits between two tens
     * (1585, 5435) and the eleven co-curricular events count up from 5701.
     *
     * @var list<array{string, string, AccountType, string|null, bool}>
     */
    public const array ADDED = [
        // A. Personnel cost, under Staff costs.
        ['5050', 'Retreat and planning', AccountType::Expense, '5000', true],
        // B. Academic expenses, under Teaching and learning.
        ['5150', 'Subscription and professional fees', AccountType::Expense, '5100', true],
        ['5160', 'Visa fees and work permit renewal', AccountType::Expense, '5100', true],
        ['5170', 'Outdoor education including transport', AccountType::Expense, '5100', true],
        ['5180', 'Library collections', AccountType::Expense, '5100', true],
        ['5190', 'Trophies and prizes', AccountType::Expense, '5100', true],
        // C. Administrative expenses, under Administration.
        ['5435', 'Transport fuel', AccountType::Expense, '5400', true],
        ['5470', 'Public relations and advertising', AccountType::Expense, '5400', true],
        ['5480', 'Tea and refreshment', AccountType::Expense, '5400', true],
        // D. Co-curricular activities: a group of its own, one account for each event on her sheet.
        ['5700', 'Co-curricular activities', AccountType::Expense, null, false],
        ['5701', 'Annual concert (Ling Gesar)', AccountType::Expense, '5700', true],
        ['5702', 'Music recital and extravaganza', AccountType::Expense, '5700', true],
        ['5703', 'Facilitators\' Day and Children\'s Day', AccountType::Expense, '5700', true],
        ['5704', 'Sports day', AccountType::Expense, '5700', true],
        ['5705', 'Sports tournament', AccountType::Expense, '5700', true],
        ['5706', 'Science exhibitions and STEAM day', AccountType::Expense, '5700', true],
        ['5707', 'Clubs and theme-based learning', AccountType::Expense, '5700', true],
        ['5708', 'Scout', AccountType::Expense, '5700', true],
        ['5709', 'Health and safety', AccountType::Expense, '5700', true],
        ['5710', 'Dzongkha inter-school quiz competition', AccountType::Expense, '5700', true],
        ['5711', 'Rimdro', AccountType::Expense, '5700', true],
        // F. Other expenses: a group of its own.
        ['5800', 'Other expenses', AccountType::Expense, null, false],
        ['5810', 'Insurance', AccountType::Expense, '5800', true],
        ['5820', 'Strategy planning', AccountType::Expense, '5800', true],
        // E. Capital expenditure, under Fixed assets.
        ['1550', 'Sports equipment', AccountType::Asset, '1500', true],
        ['1560', 'Musical instruments', AccountType::Asset, '1500', true],
        ['1570', 'Science lab equipment', AccountType::Asset, '1500', true],
        ['1580', 'Safe drinking water station', AccountType::Asset, '1500', true],
        ['1585', 'Disaster management equipment', AccountType::Asset, '1500', true],
    ];

    /**
     * Standard accounts that take her wording, code => name. Nothing else about them changes.
     *
     * @var array<string, string>
     */
    public const array RENAMED = [
        '5020' => 'Allowances (travel and DSA)',
        '5110' => 'Text books',
        '5220' => 'Utilities',
    ];

    /** Renames and adds, in the current school, as whoever is signed in (ledger.setup.manage). */
    public static function apply(): void
    {
        $save = app(SaveAccount::class);

        foreach (self::RENAMED as $code => $name) {
            $account = LedgerAccount::query()->where('code', (string) $code)->sole();
            $save->handle($account, $account->code, $name, $account->type, $account->parent_id, $account->is_postable, $account->cash_flow_activity);
        }

        /** @var array<array-key, string> $ids */
        $ids = LedgerAccount::query()->pluck('id', 'code')->all();
        foreach (self::ADDED as [$code, $name, $type, $parent, $postable]) {
            $parentId = $parent === null ? null : $ids[$parent] ?? throw new LogicException("no group {$parent} for account {$code}");
            // As the standard chart: fixed assets are investing for cash flow, expenses operating.
            $activity = $type === AccountType::Asset ? CashFlowActivity::Investing : CashFlowActivity::Operating;
            $ids[$code] = $save->handle(null, $code, $name, $type, $parentId, $postable, $activity)->id;
        }
    }
}
