<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use App\Platform\Ui\Forms\HandlesFieldErrors;
use Livewire\Component;
use Tests\Fixtures\Actions\RecordFixtureAmount;

/** A kit form with one money field: the typed ngultrum is held as a string and becomes Money only on save (HandlesFieldErrors::money). */
class FixtureMoneyForm extends Component
{
    use HandlesFieldErrors;

    public string $amount = '';

    public int $count = 3;

    /** An optional amount (HandlesFieldErrors::moneyOrNull): blank is none. */
    public string $discount = '';

    public function save(): void
    {
        $this->handleFieldErrors(fn () => app(RecordFixtureAmount::class)->handle($this->money('amount')));
    }

    public function saveDiscount(): void
    {
        $this->handleFieldErrors(fn () => app(RecordFixtureAmount::class)->optional($this->moneyOrNull('discount')));
    }

    /** Reads the money field from another property, for the kit test of a misnamed or non-string one. */
    public function saveFrom(string $property): void
    {
        $this->handleFieldErrors(fn () => app(RecordFixtureAmount::class)->handle($this->money($property)));
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <x-ui::form submit="save">
                    <x-ui::field.money name="amount" label="Amount" hint="In ngultrum" required />
                    <x-ui::field.text name="other" label="Other" />
                </x-ui::form>
            </div>
            BLADE;
    }
}
