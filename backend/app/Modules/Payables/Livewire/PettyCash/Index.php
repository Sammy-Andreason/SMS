<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\PettyCash;

use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\PettyCashReads;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Money\Money;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\RouteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/payables/petty-cash` (design 3.9, 7.2 "Petty cash"; plan E4, M6): one float (the first, or the one chosen): its
 * ledger balance now, the float level (D41: the school's setting) and what a top-up would be to bring it back, the
 * month's vouchers with the balance after each (PettyCashReads::book(): the ledger's balance, other entries such as
 * top-ups shown as such; a voided voucher struck through and its money back on its own row), and the last count.
 *
 * "Top up" (plan M6): a top-up is a transfer in Banking, which Payables cannot reach. The link to Banking's transfer
 * form (TOP_UP_ROUTE, with the float and the amount) is shown once that route exists, the viewer may open it and
 * Banking is on; until then the page says a top-up needs Banking.
 *
 * Read by whoever holds payables.report.view (its route); Record a voucher and Count the cash are offered to the holder
 * of payables.pettycash.spend.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission;

    /** Banking's transfer form (plan M6, F1), which a top-up opens. */
    public const string TOP_UP_ROUTE = 'banking.transfers.create';

    /** The float shown (an id, chosen from those offered). */
    public string $account = '';

    /** The month shown, `YYYY-MM`. */
    public string $month = '';

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $this->account = (string) array_key_first(app(PaymentAccounts::class)->pettyCash());
        $this->month = app(SchoolClock::class)->today()->format('Y-m');
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $accounts = app(PaymentAccounts::class)->pettyCash();
        if (! array_key_exists($this->account, $accounts)) {
            $this->account = (string) array_key_first($accounts);
        }
        $today = app(SchoolClock::class)->today();
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) === 1 ? CarbonImmutable::parse($this->month.'-01') : $today->startOfMonth();
        $spends = $this->may(PayablesPermission::PETTY_CASH);

        $data = [
            'accounts' => $accounts,
            'months' => self::months($today),
            'rows' => [],
            'balance' => null,
            'float' => app(Settings::class)->money('payables.petty_cash.float')->format(),
            'topUp' => null,
            'topUpUrl' => null,
            'topUpDue' => false,
            'lastCount' => null,
            'voucherUrl' => $spends ? route('payables.petty_cash.voucher', ['school' => $school]) : null,
            'countUrl' => $spends ? route('payables.petty_cash.count', ['school' => $school]) : null,
        ];
        if ($this->account !== '') {
            $reads = app(PettyCashReads::class);
            $balance = $reads->balance($this->account);
            $float = app(Settings::class)->money('payables.petty_cash.float');
            $topUp = $float->compare($balance) > 0 ? $float->minusAllowingNegative($balance) : Money::zero();
            $to = $month->endOfMonth()->startOfDay()->min($today);
            $book = $month->gt($today) ? ['rows' => []] : $reads->book($this->account, $month, $to);
            $count = $reads->lastCount($this->account);

            $data = [
                ...$data,
                'balance' => $balance->format(),
                'topUp' => $topUp->format(),
                'topUpUrl' => $topUp->isPositive() ? $this->topUpUrl($topUp) : null,
                'topUpDue' => $topUp->isPositive(),
                'opening' => isset($book['opening']) ? $book['opening']->format() : null,
                'rows' => array_map(fn (array $row): array => self::row($row, $school), $book['rows']),
                'lastCount' => $count === null ? null : [
                    'date' => $count->counted_on->format('j M Y'),
                    'counted' => $count->counted_amount->format(),
                    'ledger' => $reads->balance($this->account, $count->counted_on)->format(),
                    'agrees' => $count->counted_amount->equals($reads->balance($this->account, $count->counted_on)),
                    'note' => $count->note,
                ],
            ];
        }

        return view('payables::livewire.petty-cash.index', $data)->title(__('payables.petty_cash.title'));
    }

    /**
     * One row of the book as the page shows it.
     *
     * @param  array{kind: string, date: CarbonImmutable, voucher: PettyCashVoucher|null, change: Money, balance: Money}  $row
     * @return array{key: string, kind: string, date: string, voucherNo: string|null, url: string|null, payee: string, description: string, out: string|null, in: string|null, balance: string, voided: bool}
     */
    private static function row(array $row, School $school): array
    {
        $voucher = $row['voucher'];
        $out = $row['change']->compare(Money::zero()) < 0;

        return [
            'key' => $row['kind'].'-'.($voucher->id ?? $row['date']->toDateString()),
            'kind' => $row['kind'],
            'date' => $row['date']->format('j M Y'),
            'voucherNo' => $voucher?->voucher_no,
            'url' => $voucher === null ? null : route('payables.petty_cash.show', ['school' => $school, 'voucher' => $voucher->id]),
            'payee' => match ($row['kind']) {
                'other' => __('payables.petty_cash.other_entries'),
                'void' => __('payables.petty_cash.void_back', ['payee' => $voucher->payee ?? '']),
                default => $voucher->payee ?? '',
            },
            'description' => $voucher->description ?? '',
            'out' => $out ? $row['change']->abs()->format() : null,
            'in' => $out ? null : $row['change']->format(),
            'balance' => $row['balance']->format(),
            'voided' => $row['kind'] === 'voucher' && $voucher?->voided_at !== null,
        ];
    }

    /** The link to Banking's transfer form with the float and $amount filled, once Banking offers one (plan M6); else null. */
    private function topUpUrl(Money $amount): ?string
    {
        if (! Route::has(self::TOP_UP_ROUTE) || ! app(RouteAccess::class)->mayOpen(self::TOP_UP_ROUTE) || ! app(SchoolModules::class)->isOn('banking')) {
            return null;
        }

        return route(self::TOP_UP_ROUTE, ['school' => app(CurrentSchool::class)->require(), 'to' => $this->account, 'amount' => $amount->formatShort()]);
    }

    /**
     * The months the page offers: this one and the eleven before it, newest first.
     *
     * @return array<string, string> `YYYY-MM` => "Nov 2026"
     */
    private static function months(CarbonImmutable $today): array
    {
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $month = $today->startOfMonth()->subMonths($i);
            $months[$month->format('Y-m')] = $month->format('M Y');
        }

        return $months;
    }
}
