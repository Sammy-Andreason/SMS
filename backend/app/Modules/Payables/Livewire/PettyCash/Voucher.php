<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\PettyCash;

use App\Modules\Payables\Actions\RecordPettyCashVoucher;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Modules\Payables\Support\SupplierAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\Settings;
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
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * `/payables/petty-cash/voucher` (design 3.9, 7.2 "Petty cash"; plan E4): a petty cash voucher as the accountant writes
 * it: the float it is spent from (the first, when the school has one), the day, who was paid, what for, the account it
 * is charged to (as a bill's line), the amount (at most the school's voucher limit, which the form shows) and the
 * receipt's photo. Save records it (RecordPettyCashVoucher) and opens the float's page. A day in a closed month is
 * refused, then "Post on today's date instead" is offered (design 5.4). The form's id is made when it opens (design
 * 5.3), so a double submit records one voucher. payables.pettycash.spend: the accountant's.
 */
#[Layout('ui::layouts.school')]
class Voucher extends Component
{
    use HandlesFieldErrors, OffersPostOnToday, RequiresPermission, WithFileUploads;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['petty_cash_account_id' => 'account', 'expense_account_id' => 'expenseAccount', 'file' => 'receipt'];

    /** The voucher's id, made when the form opens (design 5.3). */
    #[Locked]
    public string $formId = '';

    /** The float it is spent from (an id, chosen from those offered; the Action checks it). */
    public string $account = '';

    public string $spentOn = '';

    public string $payee = '';

    public string $description = '';

    /** The account it is charged to (an id, chosen from those offered; the Action checks it). */
    public string $expenseAccount = '';

    public string $amount = '';

    /** The receipt's photo, while it is being chosen. */
    public ?TemporaryUploadedFile $receipt = null;

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::PETTY_CASH);
        $this->formId = (string) Str::uuid7();
        $this->spentOn = app(SchoolClock::class)->today()->toDateString();
        $this->account = (string) array_key_first(app(PaymentAccounts::class)->pettyCash());
    }

    public function save(): void
    {
        $this->requirePermission(PayablesPermission::PETTY_CASH);
        // Every field left out or typed wrong is marked at once (live test M8), with RecordPettyCashVoucher's own messages.
        $typedWell = $this->checkAll([
            fn () => $this->account !== '' || throw new FieldError('petty_cash_account_id', 'payables.petty_cash.account_invalid'),
            fn () => FieldInput::requiredDate($this->spentOn, new FieldError('spentOn', 'payables.petty_cash.date_invalid')),
            fn () => FieldInput::requiredText($this->payee, new FieldError('payee', 'payables.petty_cash.payee_required'), FieldInput::MAX_TEXT),
            fn () => FieldInput::requiredText($this->description, new FieldError('description', 'payables.petty_cash.description_required'), FieldInput::MAX_LONG_TEXT),
            fn () => $this->expenseAccount !== '' || throw new FieldError('expense_account_id', 'payables.petty_cash.expense_invalid'),
            fn () => $this->money('amount')->isPositive() || throw new FieldError('amount', 'payables.petty_cash.amount_required'),
        ], self::FIELDS);
        if (! $typedWell) {
            return;
        }

        $voucher = $this->handleFieldErrors(function (): PettyCashVoucher {
            $spentOn = FieldInput::requiredDate($this->spentOn, new FieldError('spentOn', 'payables.petty_cash.date_invalid'));

            return app(RecordPettyCashVoucher::class)->handle(
                $this->formId,
                $this->account,
                CarbonImmutable::parse($spentOn),
                $this->payee,
                $this->description,
                $this->expenseAccount,
                $this->money('amount'),
                $this->receipt,
                $this->postOnToday,
            );
        }, fields: self::FIELDS);

        if ($voucher === null) {
            // Only a closed month the spent date is in is answered by posting on today's date (design 5.4).
            $this->offerPostOnTodayAfter(RecordPettyCashVoucher::PERIOD_CLOSED);

            return;
        }

        $this->finishSave(__('payables.petty_cash.saved', ['voucher' => $voucher->voucher_no]), 'payables.petty_cash');
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::PETTY_CASH);

        return view('payables::livewire.petty-cash.voucher', [
            'accounts' => app(PaymentAccounts::class)->pettyCash(),
            'expenseOptions' => app(SupplierAccounts::class)->billOptions(),
            'limit' => app(Settings::class)->money(RecordPettyCashVoucher::LIMIT)->format(),
            'backUrl' => route('payables.petty_cash', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('payables.petty_cash.voucher_title'));
    }
}
