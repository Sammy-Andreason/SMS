<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Transfers;

use App\Modules\Banking\Actions\RecordTransfer;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Livewire\Concerns\CreatesFromBankLine;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\OffersPostOnToday;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/banking/transfers/new` (design 7.2 "Transfers and bank adjustments"; plan F1): money moved between two of the
 * school's money accounts as the accountant writes it: from, to, the day, the amount, the bank's reference and what
 * for. The link that opens it may fill any of them (`from`, `to`, `amount`, `date`, `reference`: petty cash's Top up
 * fills the float and the amount, plan M6). Save records it (RecordTransfer) and opens the transfers list. A day in a
 * closed month is refused, then "Post on today's date instead" is offered (design 5.4), forgotten when the date
 * changes. The form's id is made when it
 * opens (design 5.3), so a double submit records one transfer. banking.transfer.create: the accountant's.
 *
 * Opened from a statement line by the Reconcile screen (`line`, plan F3b, Concerns\CreatesFromBankLine): money out of
 * the bank fills `from` with it, money in fills `to`; the day, what is left of the line, its reference and what it says
 * fill the rest, and the accountant chooses the other account. After Save the transfer's entry on the bank is matched
 * to the line and the Reconcile screen opens again.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use CreatesFromBankLine, HandlesFieldErrors, OffersPostOnToday, RequiresPermission;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['from_account' => 'from', 'to_account' => 'to', 'transferred_on' => 'date'];

    /** The transfer's id, made when the form opens (design 5.3). */
    #[Locked]
    public string $formId = '';

    /** The money account it leaves (an id, chosen from those offered; the Action checks it). */
    #[Url]
    public string $from = '';

    /** The money account it reaches (an id, chosen from those offered; the Action checks it). */
    #[Url]
    public string $to = '';

    /** In ngultrum, as typed. */
    #[Url]
    public string $amount = '';

    /** The day the money moved, `YYYY-MM-DD`. */
    #[Url]
    public string $date = '';

    #[Url]
    public string $reference = '';

    public string $description = '';

    public function mount(): void
    {
        $this->requirePermission(BankingPermission::TRANSFER);
        $this->formId = (string) Str::uuid7();
        if ($this->date === '') {
            $this->date = app(SchoolClock::class)->today()->toDateString();
        }
        $this->fillFromLine(function (BankStatementLine $line, Money $left, string $bank): void {
            if ($line->money_in_amount->isPositive()) {
                $this->to = $bank;
                $this->from = $this->from === $bank ? '' : $this->from;
            } else {
                $this->from = $bank;
                $this->to = $this->to === $bank ? '' : $this->to;
            }
            $this->date = $line->txn_date->toDateString();
            $this->amount = $left->formatPlain();
            $this->reference = mb_substr($line->reference ?? '', 0, FieldInput::MAX_TEXT);
            $this->description = mb_substr($line->description, 0, FieldInput::MAX_LONG_TEXT);
        });
    }

    /** A new date: "post on today's date instead" is asked again only if that date's month is closed too. */
    public function updatedDate(): void
    {
        $this->clearPostOnToday();
    }

    public function save(): void
    {
        $this->requirePermission(BankingPermission::TRANSFER);
        // Every field left out or typed wrong is marked at once (live test M8), with RecordTransfer's own messages.
        $typedWell = $this->checkAll([
            fn () => $this->from !== '' || throw new FieldError('from_account', 'banking.transfer.account_invalid'),
            fn () => $this->to !== '' || throw new FieldError('to_account', 'banking.transfer.account_invalid'),
            fn () => FieldInput::requiredDate($this->date, new FieldError('date', 'banking.transfer.date_invalid')),
            fn () => $this->money('amount')->isPositive() || throw new FieldError('amount', 'banking.transfer.amount_required'),
            fn () => FieldInput::requiredText($this->description, new FieldError('description', 'banking.transfer.description_required'), FieldInput::MAX_LONG_TEXT),
        ], self::FIELDS);
        if (! $typedWell) {
            return;
        }

        $transfer = $this->handleFieldErrors(function (): MoneyTransfer {
            $date = FieldInput::requiredDate($this->date, new FieldError('date', 'banking.transfer.date_invalid'));

            return app(RecordTransfer::class)->handle(
                $this->formId,
                $this->from,
                $this->to,
                CarbonImmutable::parse($date),
                $this->money('amount'),
                $this->reference,
                $this->description,
                $this->postOnToday,
            );
        }, fields: self::FIELDS);

        if ($transfer === null) {
            // Only a closed month the transfer day is in is answered by posting on today's date (design 5.4).
            $this->offerPostOnTodayAfter(RecordTransfer::PERIOD_CLOSED);

            return;
        }

        $this->finishFromLine(__('banking.transfer.saved', ['amount' => $transfer->amount->format()]), 'banking.transfers',
            TransferRecorded::SOURCE_TYPE, $transfer->id, $transfer->entry_date, $transfer->amount);
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::TRANSFER);

        return view('banking::livewire.transfers.form', [
            'accounts' => app(BankingAccounts::class)->money(),
            'backUrl' => route('banking.transfers', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('banking.transfer.title'));
    }
}
