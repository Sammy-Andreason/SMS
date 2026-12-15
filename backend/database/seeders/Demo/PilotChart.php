<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Modules\Ledger\Actions\ArchiveAccount;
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
 * Her second answers, the same evening, are in it too: one co-curricular account, the loan from YDF and its interest,
 * the security deposits, no rent, and the enrichment program's facilitator payments.
 *
 * A stand-in until her full list arrives from Tally: replace ADDED, RENAMED and ARCHIVED with it then. Nothing is
 * added for her "Contingent (S.D)" (the security deposits, a liability: the standard 2400), her loan repayment (the
 * standard 2500) or her furniture and equipment (the standard 1510). Her portable volleyball court belongs in Sports
 * equipment.
 */
final class PilotChart
{
    /**
     * The accounts added, each [code, name, type, parent group's code, postable]. A group comes before the accounts
     * under it. The codes are free ones in the standard chart; where the tens ran out, one sits between two tens
     * (1585, 5435).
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
        // D. Co-curricular activities: one account for all eleven events on her sheet ("its on the same account", her
        // second answers); each bill names its event.
        ['5700', 'Co-curricular activities', AccountType::Expense, null, true],
        // F. Other expenses: a group of its own.
        ['5800', 'Other expenses', AccountType::Expense, null, false],
        ['5810', 'Insurance', AccountType::Expense, '5800', true],
        ['5820', 'Strategy planning', AccountType::Expense, '5800', true],
        // Her second answers: the loan from YDF carries interest, paid by cheque. Operating for cash flow, as every
        // expense of the standard chart is; the loan itself (2500) is financing.
        ['5830', 'Loan interest', AccountType::Expense, '5800', true],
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
        // Her second answers: the deposits students gave are owed back to them; the loan is from YDF; of the
        // enrichment program's fees, 70% is paid to its facilitators.
        '2400' => 'Security deposits held',
        '2500' => 'Loan from YDF',
        '5140' => 'Enrichment facilitator payments',
    ];

    /** Standard accounts the school has no use for, archived: it pays no rent (her second answers). */
    public const array ARCHIVED = ['5210'];

    /** Renames, archives and adds, in the current school, as whoever is signed in (ledger.setup.manage). */
    public static function apply(): void
    {
        $save = app(SaveAccount::class);

        foreach (self::RENAMED as $code => $name) {
            $account = LedgerAccount::query()->where('code', (string) $code)->sole();
            $save->handle($account, $account->code, $name, $account->type, $account->parent_id, $account->is_postable, $account->cash_flow_activity);
        }

        foreach (self::ARCHIVED as $code) {
            app(ArchiveAccount::class)->handle(LedgerAccount::query()->where('code', $code)->sole());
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
