<?php

declare(strict_types=1);

namespace App\Modules\Payables\Ledger;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SubledgerCheck;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Money\Money;
use App\Platform\Settings\SchoolModules;

/**
 * Payables' tie-out to the books (tagged `ledger.subledger_checks`; design 10.2 property 4; plan E2b), named
 * `payables.owed_per_supplier`: every supplier's balance on accounts payable (PartyBalances, one read) equals what is
 * owed on their approved, unvoided bills (BillReads::owedBySupplier, through BillOwed: the one place that says what a
 * bill owes), in both directions, so a balance for a supplier with no bill is found too.
 *
 * A school that never switched Payables on has nothing to tie, and is skipped. Once it was switched on (a switch row,
 * on or off) it is checked, as Fees' ties are: switching Payables off leaves its bills and their journals in the books.
 * Where Books setup is not complete it fails closed: any bill there is a finding.
 */
final readonly class PayablesSubledgerChecks implements SubledgerCheck, SubledgerChecks
{
    public const string NAME = 'payables.owed_per_supplier';

    public function __construct(private PartyBalances $balances, private SchoolModules $modules, private BooksSetup $books) {}

    public function checks(): array
    {
        return $this->modules->row('payables') === null ? [] : [$this];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function run(): array
    {
        if (! $this->books->isComplete()) {
            return Bill::query()->exists() ? [new Finding(self::NAME, (string) __('payables.verify.books_not_set_up'))] : [];
        }

        $balances = $this->balances->balances(BillApproved::PAYABLE, PartyKind::Supplier);
        $owed = BillReads::owedBySupplier();
        $differ = [];
        foreach (array_keys($owed + $balances) as $supplierId) {
            $expected = $owed[$supplierId] ?? Money::zero();
            $balance = $balances[$supplierId] ?? Money::zero();
            if (! $balance->equals($expected)) {
                $differ[(string) $supplierId] = [$expected, $balance];
            }
        }
        $names = $differ === [] ? [] : Supplier::query()->whereKey(array_keys($differ))->pluck('name', 'id')->all();

        $findings = [];
        foreach ($differ as $supplierId => [$expected, $balance]) {
            $findings[] = new Finding(self::NAME, (string) __('payables.verify.owed_differs', [
                'supplier' => is_string($names[$supplierId] ?? null) ? $names[$supplierId] : $supplierId,
                'owed' => $expected->format(),
                'balance' => $balance->format(),
            ]));
        }

        return $findings;
    }
}
