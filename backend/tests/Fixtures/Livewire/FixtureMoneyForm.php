<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\MoneyInput;
use Livewire\Component;
use Tests\Fixtures\Actions\RecordFixtureAmount;

/** A kit form with one money field: the typed ngultrum is held as a string and becomes Money only on save. */
class FixtureMoneyForm extends Component
{
    use HandlesFieldErrors;

    public string $amount = '';

    public function save(): void
    {
        $this->handleFieldErrors(fn () => app(RecordFixtureAmount::class)->handle(MoneyInput::toMoney($this->amount, 'amount')));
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
