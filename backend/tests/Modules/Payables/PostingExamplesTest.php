<?php

declare(strict_types=1);

use App\Modules\Payables\Documents\PostingExamplesPdf;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Smalot\PdfParser\Parser;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;

/*
 * payables:posting-examples (design 10.5; plan G5): the worked example of every payables posting recipe, P11 to P14,
 * at the school's own accounts, as one PDF for its accountant to sign off, as fees:posting-examples does for fees.
 * Made of the real recipes, for a made-up supplier.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** @param  array<string, mixed>  $parameters */
function payablesExamplesCommand(array $parameters): PendingCommand
{
    $pending = http()->artisan('payables:posting-examples', $parameters);

    return $pending instanceof PendingCommand ? $pending : throw new LogicException('The command ran without being mocked.');
}

it('shows every payables recipe\'s journal at the school\'s own accounts', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    Bills::books();

    $contents = app(PostingExamplesPdf::class)->contents('the console');
    $byCode = [];
    foreach ($contents['examples'] as $example) {
        $byCode[] = [$example['code'], $example['title'], "{$example['on']}: {$example['description']}", $example['source'], $example['opening'], array_map(fn (array $line): string => implode(' | ', $line), $example['lines'])];
    }

    expect($contents['title'])->toBe('Payables posting examples')
        ->and($byCode)->toBe([
            ['P11', 'A supplier\'s bill approved', '10 Mar 2027: Bill INV-204 from the supplier', 'payables.bill, approved', false, ['5120 Stationery and printing |  | Nu. 12,000.00 | ', '1510 Furniture and equipment |  | Nu. 30,000.00 | ', '2000 Accounts payable | the supplier |  | Nu. 42,000.00']],
            ['P12', 'An opening bill', '1 Jan 2027: Opening balance: owed on 1 January 2027', 'payables.bill, approved', true, ['3900 Opening balance equity |  | Nu. 8,000.00 | ', '2000 Accounts payable | the supplier |  | Nu. 8,000.00']],
            ['P13', 'A bill paid, with tax deducted', '25 Mar 2027: Payment PV-2027-000001', 'payables.bill_payment, recorded', false, ['2000 Accounts payable | the supplier | Nu. 42,000.00 | ', '1100 Bank of Bhutan |  |  | Nu. 41,160.00', '2200 Tax deducted at source payable |  |  | Nu. 840.00']],
            ['P14', 'Petty cash spent', '28 Mar 2027: Petty cash PC-2027-000001', 'payables.petty_cash_voucher, recorded', false, ['5120 Stationery and printing |  | Nu. 1,500.00 | ', '1020 Petty cash |  |  | Nu. 1,500.00']],
        ]);
    foreach ($contents['examples'] as $example) {
        expect($example['explanation'])->not->toStartWith('payables.posting_examples.');
    }
});

it('writes the payables examples as one PDF from the console, and refuses a school without Payables in words', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    [$school] = Bills::books();
    ActsInSchool::none();
    $path = sys_get_temp_dir().'/payables-examples-'.Str::uuid7().'.pdf';

    try {
        payablesExamplesCommand(['--school' => $school->slug, '--output' => $path])
            ->expectsOutputToContain("The posting examples are written to {$path}.")
            ->assertSuccessful()
            ->run();

        $text = implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent((string) file_get_contents($path))->getPages()));
        expect($text)->toContain('Payables posting examples', $school->name, 'P11. A supplier\'s bill approved', 'P14. Petty cash spent', 'Accountant\'s sign-off', 'the console');
    } finally {
        @unlink($path);
    }

    // Books set up but Payables never switched on: no Accounts payable to show.
    $other = School::factory()->create();
    feesBooksOf($other);
    ActsInSchool::none();
    payablesExamplesCommand(['--school' => $other->slug, '--output' => sys_get_temp_dir().'/never-written.pdf'])
        ->expectsOutputToContain('Payables is not switched on')
        ->assertFailed()
        ->run();
    expect(file_exists(sys_get_temp_dir().'/never-written.pdf'))->toBeFalse();
});
