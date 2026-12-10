<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Adjustments;

use App\Modules\Banking\Actions\RecordBankAdjustment;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Livewire\Concerns\CreatesFromBankLine;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\BankLines;
use App\Platform\Ui\BankLineSave;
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
 *
 * Opened from a statement line by the Reconcile screen (`line`, plan F3b, Concerns\CreatesFromBankLine): the bank, the
 * day, the direction, what is left of the line and what it says fill the form; on Save RecordBankAdjustment holds the
 * line and matches the adjustment to it, and the Reconcile screen opens again. A line matched or set aside already (the
 * browser's Back after a save from it) is said to be, with a link back to Reconcile, and the form is not offered (live
 * re-test N9).
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use CreatesFromBankLine, HandlesFieldErrors, OffersPostOnToday, RequiresPermission;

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

    /**
     * Opened from a line matched or set aside already (the browser's Back after a save from it, or another tab): the
     * address of its Reconcile screen. The form then says so and offers no save (live re-test N9).
     */
    #[Locked]
    public ?string $lineDone = null;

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
        $this->lineDone = app(BankLines::class)->done($this->line);
        $this->fillFromLine(function (BankStatementLine $line, Money $left, string $bank): void {
            $this->bank = $bank;
            $this->date = $line->txn_date->toDateString();
            $this->direction = ($line->money_in_amount->isPositive() ? AdjustmentDirection::MoneyIn : AdjustmentDirection::MoneyOut)->value;
            $this->amount = $left->formatPlain();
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
        // The statement line the form was opened from: held, refused when matched already, and matched by the Action.
        $fromLine = $this->line === '' ? null : new BankLineSave($this->line);

        $adjustment = $this->handleFieldErrors(function () use ($fromLine): BankAdjustment {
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
                $fromLine,
            );
        }, fields: self::FIELDS);

        if ($adjustment === null) {
            $this->sayIfLineDone();
            // Only a closed month the bank's date is in is answered by posting on today's date (design 5.4).
            $this->offerPostOnTodayAfter(RecordBankAdjustment::PERIOD_CLOSED);

            return;
        }

        $this->finishFromLine(__('banking.adjustment.saved', ['amount' => $adjustment->amount->format()]), 'banking.adjustments',
            BankAdjustmentRecorded::SOURCE_TYPE, $adjustment->id, $adjustment->entry_date, $adjustment->amount, $fromLine);
    }

    /** @var array<string, string>|null the banks offered, read once a request */
    private ?array $banks = null;

    /** @return array<string, string> */
    private function banks(): array
    {
        return $this->banks ??= app(BankingAccounts::class)->banks();
    }

    /**
     * After a refused save: when the statement line the form was opened from was matched or set aside meanwhile (another
     * tab), the form says so and offers no save (live re-test N9), whatever the refusal was.
     */
    private function sayIfLineDone(): void
    {
        $this->lineDone = app(BankLines::class)->done($this->line);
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
