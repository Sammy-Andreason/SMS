<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Actions\RecordOutstandingItems;
use App\Modules\Ledger\Actions\VoidOutstandingItems;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\OutstandingDirection;
use App\Modules\Ledger\Support\LedgerText;
use App\Modules\Ledger\Support\OpeningMonth;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/books/opening/outstanding` (Phase F review I-3): a bank's outstanding items at switch-over. Choose a bank; with
 * no list standing, type the bank's own statement balance that day (in credit or overdrawn) and each cheque written
 * and not yet presented and each deposit not yet credited (date, reference, description, which way, amount), with
 * the working against the bank's typed opening figure; Record posts them (RecordOutstandingItems). A list standing is
 * shown read only, with Void (with a reason, after a confirm; VoidOutstandingItems). Read only once the switch-over
 * month is closed. ledger.journal.post, checked on every request (boot), as the opening balances.
 */
#[Layout('ui::layouts.school')]
class OutstandingItems extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    /** The methods it writes through, which the form guard rail walks (ScreenPermissionsTest; re-review minor 4). */
    public const array SUBMITS = ['record', 'confirmVoid'];

    /** The bank's ledger account id. Named without `Id`: chosen from the list; the Action checks it is a bank. */
    #[Url]
    public string $bank = '';

    /** The statement balance at switch-over, as typed, and whether the bank was overdrawn. */
    public string $statement = '';

    public bool $overdrawn = false;

    /** @var list<array{key: string, date: string, reference: string, description: string, direction: string, amount: string}> */
    public array $items = [];

    public function boot(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);
    }

    public function mount(): void
    {
        $banks = $this->banks();
        if (! isset($banks[$this->bank])) {
            $this->bank = (string) array_key_first($banks);
        }
        $this->addItem();
    }

    public function updatedBank(): void
    {
        $this->resetErrorBag();
        $this->statement = '';
        $this->overdrawn = false;
        $this->items = [];
        $this->addItem();
    }

    public function addItem(): void
    {
        $this->items[] = ['key' => (string) Str::uuid7(), 'date' => '', 'reference' => '', 'description' => '', 'direction' => OutstandingDirection::Out->value, 'amount' => ''];
    }

    public function removeItem(int $index): void
    {
        $this->items = array_values(array_filter($this->items, fn (int $at): bool => $at !== $index, ARRAY_FILTER_USE_KEY));
    }

    /** Records the list as typed. */
    public function record(): void
    {
        $recorded = $this->attempt(function (): void {
            $statement = $this->money('statement');
            $items = [];
            foreach ($this->items as $index => $item) {
                $items[] = [
                    'date' => CarbonImmutable::parse(FieldInput::requiredDate($item['date'], new FieldError("items.{$index}.date", 'ledger.outstanding.date_required'))),
                    'reference' => $item['reference'],
                    'description' => $item['description'],
                    'direction' => OutstandingDirection::tryFrom($item['direction']) ?? OutstandingDirection::Out,
                    'amount' => $this->moneyOrNull("items.{$index}.amount") ?? Money::zero(),
                ];
            }
            app(RecordOutstandingItems::class)->handle($this->bank, $this->overdrawn ? Money::zero()->minusAllowingNegative($statement) : $statement, $items);
        }, fields: fn (): array => ['account' => 'bank', 'statement' => 'statement', 'items' => 'formError', 'form' => 'formError', ...$this->itemFields()]);
        if ($recorded) {
            $this->items = [];
            $this->addItem();
            $this->statement = '';
            $this->overdrawn = false;
            $this->showSaved((string) __('ledger.outstanding.recorded'));
        }
    }

    /** Opens the Void dialog for the list standing on the bank. */
    public function askVoid(): void
    {
        $list = $this->standing() ?? abort(404);
        $this->ask('void', $list->id);
    }

    /** The dialog's confirm: voids the list it was opened for, with the reason typed. */
    public function confirmVoid(): void
    {
        $listId = $this->asked('void');
        $list = $listId === null ? null : OutstandingList::query()->find($listId);
        if ($list === null) {
            return;
        }
        if ($this->attempt(fn () => app(VoidOutstandingItems::class)->handle($list, $this->reason))) {
            $this->stopAsking();
            $this->showSaved((string) __('ledger.outstanding.voided'));
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }

    public function render(): View
    {
        $month = app(OpeningMonth::class);
        $switchOver = $month->switchOver();
        $standing = $this->standing();
        $figure = $this->bank === '' || ! Str::isUuid($this->bank) ? null : OpeningFigure::query()->where('account_id', $this->bank)->first();
        $typed = $figure === null ? Money::zero() : $figure->debit_amount->minusAllowingNegative($figure->credit_amount);

        return view('ledger::livewire.outstanding-items', [
            'school' => app(CurrentSchool::class)->require(),
            'banks' => $this->banks(),
            'switchOver' => $switchOver === null ? null : LedgerText::day($switchOver),
            'locked' => $month->isLocked(),
            'figure' => LedgerText::balance($typed),
            'standing' => $standing === null ? null : [
                'statement' => LedgerText::balance($standing->statementBalance()),
                'items' => array_values($standing->items->map(fn (OutstandingItem $item): array => [
                    'date' => LedgerText::day($item->item_date),
                    'reference' => $item->reference ?? '',
                    'description' => $item->description,
                    'direction' => (string) __($item->direction->labelKey()),
                    'amount' => $item->amount->format(),
                ])->all()),
            ],
            'directions' => array_combine(array_map(fn (OutstandingDirection $d): string => $d->value, OutstandingDirection::cases()), array_map(fn (OutstandingDirection $d): string => (string) __($d->labelKey()), OutstandingDirection::cases())),
            'worked' => $this->worked(),
            'ties' => $this->worked() === LedgerText::balance($typed),
        ])->title(__('ledger.outstanding.title'));
    }

    /**
     * The school's bank accounts that take entries, by code: id => label.
     *
     * @return array<string, string>
     */
    private function banks(): array
    {
        $banks = [];
        foreach (LedgerAccount::query()->where('money_kind', MoneyKind::Bank->value)->postable()->orderBy('code')->get() as $account) {
            $banks[$account->id] = $account->label();
        }

        return $banks;
    }

    /** The list standing on the chosen bank, with its items; null when none does. */
    private function standing(): ?OutstandingList
    {
        return $this->bank === '' || ! Str::isUuid($this->bank) ? null
            : OutstandingList::query()->where('account_id', $this->bank)->whereNull('voided_at')->with('items')->first();
    }

    /** The statement balance less the items out plus the items in, as typed so far (an amount not yet readable is nothing). */
    private function worked(): string
    {
        $worked = self::lenient($this->statement);
        if ($this->overdrawn) {
            $worked = Money::zero()->minusAllowingNegative($worked);
        }
        foreach ($this->items as $item) {
            $amount = self::lenient($item['amount']);
            $worked = $item['direction'] === OutstandingDirection::In->value ? $worked->plus($amount) : $worked->minusAllowingNegative($amount);
        }

        return LedgerText::balance($worked);
    }

    private static function lenient(string $typed): Money
    {
        try {
            return trim($typed) !== '' ? Money::parse(trim($typed)) : Money::zero();
        } catch (InvalidAmount) {
            return Money::zero();
        }
    }

    /**
     * Each item's fields as the Action names them, kept as they are (the default would camel-case them).
     *
     * @return array<string, string>
     */
    private function itemFields(): array
    {
        $fields = [];
        foreach (array_keys($this->items) as $index) {
            foreach (['date', 'reference', 'description', 'amount'] as $field) {
                $fields["items.{$index}.{$field}"] = "items.{$index}.{$field}";
            }
        }

        return $fields;
    }
}
