<?php

declare(strict_types=1);

use App\Platform\Money\Money;
use Livewire\Livewire;
use Tests\Fixtures\Actions\RecordFixtureAmount;
use Tests\Fixtures\Livewire\FixtureMoneyForm;

beforeEach(function (): void {
    app()->instance(RecordFixtureAmount::class, new RecordFixtureAmount);
});

/** @return list<int> */
function savedChhetrum(): array
{
    return array_map(fn (Money $amount): int => $amount->chhetrum, app(RecordFixtureAmount::class)->saved);
}

it('the money field stores chhetrum', function (): void {
    Livewire::test(FixtureMoneyForm::class)->set('amount', '14,000')->call('save')->assertHasNoErrors();
    Livewire::test(FixtureMoneyForm::class)->set('amount', '14000.50')->call('save')->assertHasNoErrors();
    // The form trims whatever whitespace surrounds a pasted amount.
    Livewire::test(FixtureMoneyForm::class)->set('amount', "\t14000\r\n")->call('save')->assertHasNoErrors();

    expect(savedChhetrum())->toBe([1_400_000, 1_400_050, 1_400_000]);
});

it('shows a typed amount it cannot read under the money field', function (string $typed, string $key): void {
    $form = Livewire::test(FixtureMoneyForm::class)->set('amount', $typed)->call('save');

    $form->assertHasErrors(['amount']);
    expect(livewireErrors($form)->first('amount'))->toBe(__($key));
    $form->assertSeeInOrder(['Amount', __($key), 'Other'])->assertSeeHtml('id="amount-error"');
    expect(savedChhetrum())->toBe([]);
})->with([
    'letters' => ['14k', 'ui.money.invalid'],
    'three decimals' => ['14000.505', 'ui.money.invalid'],
    'negative' => ['-5', 'ui.money.invalid'],
    'blank' => ['  ', 'ui.money.required'],
    'a NUL byte' => ["14000\0", 'ui.money.invalid'],
    // The Action's own refusal lands under the same field.
    'zero, refused by the Action' => ['0', 'school.forbidden'],
]);

it('renders the money field as a decimal text input in ngultrum, bound with wire:model', function (): void {
    $html = Livewire::test(FixtureMoneyForm::class)->html();

    expect($html)->toContain('wire:model="amount"')
        ->toContain('inputmode="decimal"')
        ->toContain('type="text"')
        ->toContain('<span class="ui-hint" aria-hidden="true">'.Money::SYMBOL.'</span>')
        ->toContain('class="ui-input text-right tabular-nums"')
        ->toContain('aria-describedby="amount-hint"')
        ->toContain('required');
});

it('treats a missing or non-string money property as a programming error, not a blank amount', function (string $property): void {
    expect(fn () => Livewire::test(FixtureMoneyForm::class)->call('saveFrom', $property))->toThrow(LogicException::class);
})->with(['missing' => ['nope'], 'an int' => ['count']]);

it('reads an optional money field as none when blank, and refuses text it cannot read', function (): void {
    Livewire::test(FixtureMoneyForm::class)->set('discount', '  ')->call('saveDiscount')->assertHasNoErrors();
    Livewire::test(FixtureMoneyForm::class)->set('discount', '1,500.25')->call('saveDiscount')->assertHasNoErrors();
    Livewire::test(FixtureMoneyForm::class)->set('discount', '0')->call('saveDiscount')->assertHasNoErrors();

    expect(app(RecordFixtureAmount::class)->optional)->toEqual([null, Money::chhetrum(150_025), Money::zero()]);

    $form = Livewire::test(FixtureMoneyForm::class)->set('discount', '15k')->call('saveDiscount');
    $form->assertHasErrors(['discount']);
    expect(livewireErrors($form)->first('discount'))->toBe(__('ui.money.invalid'))
        ->and(app(RecordFixtureAmount::class)->optional)->toHaveCount(3)
        ->and(fn () => Livewire::test(FixtureMoneyForm::class)->call('saveFrom', 'count'))->toThrow(LogicException::class);
});
