<?php

declare(strict_types=1);

use App\Modules\Banking\Documents\PostingExamplesPdf;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Smalot\PdfParser\Parser;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;

/*
 * banking:posting-examples (design 10.5; plan G5): the worked example of every banking posting recipe, P15 to P17, at
 * the school's own accounts, as one PDF for its accountant to sign off. Made of the real recipes.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** @param  array<string, mixed>  $parameters */
function bankingExamplesCommand(array $parameters): PendingCommand
{
    $pending = http()->artisan('banking:posting-examples', $parameters);

    return $pending instanceof PendingCommand ? $pending : throw new LogicException('The command ran without being mocked.');
}

it('shows every banking recipe\'s journal at the school\'s own accounts', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    Banking::books();

    $contents = app(PostingExamplesPdf::class)->contents('the console');
    $byCode = [];
    foreach ($contents['examples'] as $example) {
        $byCode[] = [$example['code'], $example['title'], "{$example['on']}: {$example['description']}", $example['source'], array_map(fn (array $line): string => implode(' | ', $line), $example['lines'])];
    }

    expect($contents['title'])->toBe('Banking posting examples')
        ->and($byCode)->toBe([
            ['P15', 'Money moved between accounts', '15 Mar 2027: Cash banked', 'banking.transfer, recorded', ['1100 Bank of Bhutan |  | Nu. 25,000.00 | ', '1010 Cash on hand |  |  | Nu. 25,000.00']],
            ['P16', 'A bank charge', '31 Mar 2027: Service charge, March', 'banking.adjustment, recorded', ['5460 Bank charges |  | Nu. 150.00 | ', '1100 Bank of Bhutan |  |  | Nu. 150.00']],
            ['P17', 'Bank interest', '31 Mar 2027: Interest, March', 'banking.adjustment, recorded', ['1100 Bank of Bhutan |  | Nu. 420.00 | ', '4210 Bank interest |  |  | Nu. 420.00']],
        ]);
});

it('writes the banking examples as one PDF from the console, and refuses a school without Banking in words', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    [$school] = Banking::books();
    ActsInSchool::none();
    $path = sys_get_temp_dir().'/banking-examples-'.Str::uuid7().'.pdf';

    try {
        bankingExamplesCommand(['--school' => $school->slug, '--output' => $path])->assertSuccessful()->run();
        $text = implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent((string) file_get_contents($path))->getPages()));
        expect($text)->toContain('Banking posting examples', 'P15. Money moved between accounts', 'P17. Bank interest', 'Accountant\'s sign-off');
    } finally {
        @unlink($path);
    }

    $other = School::factory()->create();
    feesBooksOf($other);
    ActsInSchool::none();
    bankingExamplesCommand(['--school' => $other->slug, '--output' => sys_get_temp_dir().'/never-written.pdf'])
        ->expectsOutputToContain('Banking is not switched on')
        ->assertFailed()
        ->run();
});
