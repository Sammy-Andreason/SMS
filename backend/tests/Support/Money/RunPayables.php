<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SubledgerCheck;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Posting\BillApproved;

/**
 * The money property run's own record of what each supplier is owed (phase E review I6 b), kept from what each step
 * did, apart from Payables' own reading of its rows (BillReads): per supplier, the bills posted (approved, an opening
 * bill too) less those voided, less the payments that stand (what they settled: the amount paid plus the tax
 * deducted). Tied to Accounts payable per supplier in both directions after every step, beside Payables' own tie, so a
 * mistake made the same way in BillReads and a posting recipe still shows. Each event is recorded by its document's
 * id, so a replay that returns the same document records nothing new. install() binds and tags it as RunSubledger is.
 */
final class RunPayables implements SubledgerCheck, SubledgerChecks
{
    public const string CHECK = 'money_property.payable_per_supplier';

    /** @var array<string, array{supplier: string, chhetrum: int}> bill id => what it put on its supplier */
    private array $posted = [];

    /** @var array<string, true> */
    private array $voided = [];

    /** @var array<string, array{supplier: string, chhetrum: int}> payment id => what it settled */
    private array $paid = [];

    /** @var array<string, true> */
    private array $paymentsVoided = [];

    public static function install(): self
    {
        // Tagged once per application, as RunSubledger: a later run replaces the instance, the tag resolves it afresh.
        $tagged = app()->bound(self::class);
        $record = new self;
        app()->instance(self::class, $record);
        if (! $tagged) {
            app()->tag([self::class], SubledgerChecks::TAG);
        }

        return $record;
    }

    /** $bill was approved (or recorded as an opening bill): it is owed to its supplier. */
    public function billPosted(Bill $bill): void
    {
        $this->posted[$bill->id] ??= ['supplier' => $bill->supplier_id, 'chhetrum' => $bill->total_amount->chhetrum];
    }

    /** $bill, posted before, was voided: it is owed no more. */
    public function billVoided(Bill $bill): void
    {
        $this->voided[$bill->id] = true;
    }

    /** $payment was recorded: what it settled comes off its supplier. */
    public function paid(BillPayment $payment): void
    {
        $this->paid[$payment->id] ??= ['supplier' => $payment->supplier_id, 'chhetrum' => $payment->settled()->chhetrum];
    }

    /** $payment was voided: what it settled is owed again. */
    public function paymentVoided(BillPayment $payment): void
    {
        $this->paymentsVoided[$payment->id] = true;
    }

    /** @return array<string, int> chhetrum owed by supplier id, by the run's record */
    public function owed(): array
    {
        $owed = [];
        foreach ($this->posted as $id => $bill) {
            $owed[$bill['supplier']] = ($owed[$bill['supplier']] ?? 0) + (isset($this->voided[$id]) ? 0 : $bill['chhetrum']);
        }
        foreach ($this->paid as $id => $payment) {
            $owed[$payment['supplier']] = ($owed[$payment['supplier']] ?? 0) - (isset($this->paymentsVoided[$id]) ? 0 : $payment['chhetrum']);
        }

        return $owed;
    }

    public function checks(): array
    {
        return [$this];
    }

    public function name(): string
    {
        return self::CHECK;
    }

    public function run(): array
    {
        $balances = app(PartyBalances::class)->balances(BillApproved::PAYABLE, PartyKind::Supplier);
        $owed = $this->owed();
        $findings = [];
        foreach (array_keys($owed + $balances) as $supplierId) {
            $mine = $owed[$supplierId] ?? 0;
            $balance = isset($balances[$supplierId]) ? $balances[$supplierId]->chhetrum : 0;
            if ($balance !== $mine) {
                $findings[] = new Finding(self::CHECK, "Supplier {$supplierId} is owed {$mine} by the run's record, {$balance} on Accounts payable.");
            }
        }

        return $findings;
    }
}
