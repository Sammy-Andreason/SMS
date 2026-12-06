<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Adjustments;

use App\Modules\Banking\Actions\RecordBankAdjustment;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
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
 * `/banking/adjustments/new` (design 7.2 "Transfers and bank adjustments"; plan F1): what a bank did on its own, as the
 * statement shows it: the bank (the first, when the school has one), the day, money out (a charge) or in (interest), the
 * amount, what for, and the account on the other side (Bank charges or Bank interest earned when none is chosen). Save
 * records it (RecordBankAdjustment) and opens the adjustments list. A day in a closed month is refused, then "Post on
 * today's date instead" is offered (design 5.4; F1 fix round 1), forgotten when the date changes. The form's id is made
 * when it opens (design 5.3).
 * banking.transfer.create: the accountant's.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, OffersPostOnToday, RequiresPermission;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['bank_account' => 'bank', 'adjusted_on' => 'date', 'counter_account' => 'counter'];

    /** The adjustment's id, made when the form opens (design 5.3). */
    #[Locked]
    public string $formId = '';

    /** The bank (an id, chosen from those offered; the Action checks it). */
    #[Url]
    public string $bank = '';

    /** `money_out` or `money_in`. */
    public string $direction = 'money_out';

    #[Url]
    public string $amount = '';

    #[Url]
    public string $date = '';

    public string $description = '';

    /** The account on the other side (an id), or '' for the default of the direction. */
    public string $counter = '';

    public function mount(): void
    {
        $this->requirePermission(BankingPermission::TRANSFER);
        $this->formId = (string) Str::uuid7();
        if ($this->date === '') {
            $this->date = app(SchoolClock::class)->today()->toDateString();
        }
        if ($this->bank === '') {
            $this->bank = (string) array_key_first($this->banks());
        }
    }

    /** A new date: "post on today's date instead" is asked again only if that date's month is closed too. */
    public function updatedDate(): void
    {
        $this->clearPostOnToday();
    }

    public function save(): void
    {
        $this->requirePermission(BankingPermission::TRANSFER);

        $adjustment = $this->handleFieldErrors(function (): BankAdjustment {
            $date = FieldInput::requiredDate($this->date, new FieldError('date', 'banking.adjustment.date_invalid'));
            $direction = AdjustmentDirection::tryFrom($this->direction) ?? throw new FieldError('direction', 'banking.adjustment.direction_invalid');

            return app(RecordBankAdjustment::class)->handle(
                $this->formId,
                $this->bank,
                CarbonImmutable::parse($date),
                $direction,
                $this->counter === '' ? null : $this->counter,
                $this->money('amount'),
                $this->description,
                $this->postOnToday,
            );
        }, fields: self::FIELDS);

        if ($adjustment === null) {
            // Only a closed month the bank's date is in is answered by posting on today's date (design 5.4).
            $this->offerPostOnTodayAfter(RecordBankAdjustment::PERIOD_CLOSED);

            return;
        }

        $this->finishSave(__('banking.adjustment.saved', ['amount' => $adjustment->amount->format()]), 'banking.adjustments');
    }

    /** @var array<string, string>|null the banks offered, read once a request */
    private ?array $banks = null;

    /** @return array<string, string> */
    private function banks(): array
    {
        return $this->banks ??= app(BankingAccounts::class)->banks();
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::TRANSFER);
        $directions = [];
        foreach (AdjustmentDirection::cases() as $case) {
            $directions[$case->value] = (string) __($case->labelKey());
        }

        return view('banking::livewire.adjustments.form', [
            'banks' => $this->banks(),
            'directions' => $directions,
            'counters' => app(BankingAccounts::class)->counters(),
            'backUrl' => route('banking.adjustments', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('banking.adjustment.title'));
    }
}
