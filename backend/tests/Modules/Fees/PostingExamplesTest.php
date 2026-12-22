<?php

declare(strict_types=1);

use App\Modules\Fees\Documents\PostingExamplesPdf;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeHead;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Smalot\PdfParser\Parser;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;

/*
 * fees:posting-examples (design 10.5): the worked example of every fee posting recipe, P1 to P10 with P2, P7 and the
 * opening charge's cancellation, at the school's own accounts, as one PDF for its accountant to sign off before
 * fees go live. Made of the real recipes, for a made-up student, at the Nu. 14,000 monthly default.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** @param  array<string, mixed>  $parameters */
function postingExamplesCommand(array $parameters): PendingCommand
{
    $pending = http()->artisan('fees:posting-examples', $parameters);

    return $pending instanceof PendingCommand ? $pending : throw new LogicException('The command ran without being mocked.');
}

it('shows every recipe\'s journal at the school\'s own accounts', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    FeeDues::school();

    $contents = app(PostingExamplesPdf::class)->contents('the console');
    $byCode = [];
    foreach ($contents['examples'] as $example) {
        $byCode[] = [$example['code'], $example['title'], "{$example['on']}: {$example['description']}", $example['source'], $example['opening'], array_map(fn (array $line): string => implode(' | ', $line), $example['lines'])];
    }

    expect($contents['title'])->toBe('Fee posting examples')
        ->and($contents['printedBy'])->toBe('the console')
        ->and($byCode)->toBe([
            ['P1', 'A charge issued', '1 Mar 2027: Tuition, March 2027', 'fees.charge, issued', false, ['1200 Fees receivable | the student | Nu. 14,000.00 | ', '4010 Tuition fees |  |  | Nu. 14,000.00']],
            ['P2', 'Opening arrears', '1 Jan 2027: Opening balance: owed on 1 January 2027', 'fees.charge, issued', true, ['1200 Fees receivable | the student | Nu. 28,000.00 | ', '3900 Opening balance equity |  |  | Nu. 28,000.00']],
            ['P3', 'A concession', '1 Mar 2027: Concession: Tuition, March 2027', 'fees.adjustment, applied', false, ['4100 Fee concessions and scholarships |  | Nu. 1,400.00 | ', '1200 Fees receivable | the student |  | Nu. 1,400.00']],
            // Pilot plan F2.2: a plan discount earned by paying the year's tuition in time (5% of Nu. 1,68,000).
            ['P23', 'A discount earned by paying in time', '31 Mar 2027: Discount for paying in time: Tuition, March 2027 to February 2028', 'fees.adjustment, applied', false, ['4100 Fee concessions and scholarships |  | Nu. 8,400.00 | ', '1200 Fees receivable | the student |  | Nu. 8,400.00']],
            ['P4', 'A charge cancelled', '20 Mar 2027: Cancelled: Tuition, March 2027', 'fees.adjustment, applied', false, ['4010 Tuition fees |  | Nu. 14,000.00 | ', '1200 Fees receivable | the student |  | Nu. 14,000.00']],
            ['P4', 'An opening charge cancelled', '20 Mar 2027: Cancelled: Opening balance', 'fees.adjustment, applied', false, ['3900 Opening balance equity |  | Nu. 14,000.00 | ', '1200 Fees receivable | the student |  | Nu. 14,000.00']],
            ['P5', 'A charge written off', '20 Mar 2027: Written off: Tuition, March 2027', 'fees.adjustment, applied', false, ['5500 Bad debts written off |  | Nu. 14,000.00 | ', '1200 Fees receivable | the student |  | Nu. 14,000.00']],
            ['P6', 'A payment recorded', '12 Mar 2027: Payment, receipt RCT-2027-000001', 'fees.payment, recorded', false, ['1100 Bank of Bhutan |  | Nu. 20,000.00 | ', '1200 Fees receivable | the student |  | Nu. 14,000.00', '2100 Fees received in advance | the student |  | Nu. 6,000.00']],
            ['P7', 'An opening credit', '1 Jan 2027: Opening balance: OPN-2027-000001', 'fees.payment, recorded', true, ['3900 Opening balance equity |  | Nu. 6,000.00 | ', '2100 Fees received in advance | the student |  | Nu. 6,000.00']],
            ['P8', 'Advance applied', '1 Apr 2027: Advance applied: Tuition, April 2027', 'fees.allocation, applied', false, ['2100 Fees received in advance | the student | Nu. 6,000.00 | ', '1200 Fees receivable | the student |  | Nu. 6,000.00']],
            ['P9', 'An allocation released', '20 Mar 2027: Released: Tuition, March 2027', 'fees.allocation, released', false, ['1200 Fees receivable | the student | Nu. 14,000.00 | ', '2100 Fees received in advance | the student |  | Nu. 14,000.00']],
            ['P10', 'A refund paid', '26 Mar 2027: Refund RFD-2027-000001', 'fees.refund, paid', false, ['2100 Fees received in advance | the student | Nu. 6,000.00 | ', '1100 Bank of Bhutan |  |  | Nu. 6,000.00']],
            // Pilot plan B2.2a: shown when the school has the fees.deposit mapping (ruling R88).
            ['P24', 'A security deposit received', '12 Mar 2027: Security deposit DEP-2027-000001', 'fees.deposit, recorded', false, ['1100 Bank of Bhutan |  | Nu. 12,500.00 | ', '2400 Security deposits held | the student |  | Nu. 12,500.00']],
            // Pilot plan B2.3: a deposit held at the switch-over, against opening balance equity.
            ['P25', 'A security deposit held at the switch-over', '1 Jan 2027: Opening balance: security deposit OPN-2027-000002', 'fees.deposit, recorded', true, ['3900 Opening balance equity |  | Nu. 12,500.00 | ', '2400 Security deposits held | the student |  | Nu. 12,500.00']],
            // Pilot plan B2.4b: a release's part kept for damages, and its part used for fees.
            ['P21', 'A security deposit kept for damages', '1 Jun 2027: Security deposit kept for damages', 'fees.deposit_release, kept', false, ['2400 Security deposits held | the student | Nu. 2,500.00 | ', '4295 Deposits kept for damages |  |  | Nu. 2,500.00']],
            ['P22', 'A security deposit used for fees', '1 Jun 2027: Security deposit used for fees, DEP-2027-000002', 'fees.payment, recorded', false, ['2400 Security deposits held | the student | Nu. 2,000.00 | ', '2100 Fees received in advance | the student |  | Nu. 2,000.00']],
            // Pilot plan B2.5: its refund part paid back from the bank.
            ['P20', 'A security deposit refunded', '5 Jun 2027: Security deposit refund RF-2027-000002', 'fees.deposit_release, paid', false, ['2400 Security deposits held | the student | Nu. 8,000.00 | ', '1100 Bank of Bhutan |  |  | Nu. 8,000.00']],
        ]);
    // Every example has its explanation (a missing key would show the key itself).
    foreach ($contents['examples'] as $example) {
        expect($example['explanation'])->not->toStartWith('fees.posting_examples.');
    }
});

it('writes the examples as one PDF for the school named, from the console', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['school' => $school] = FeeDues::school();
    ActsInSchool::none();
    $path = sys_get_temp_dir().'/posting-examples-'.Str::uuid7().'.pdf';

    try {
        postingExamplesCommand(['--school' => $school->slug, '--output' => $path])
            ->expectsOutputToContain("The posting examples are written to {$path}.")
            ->assertSuccessful()
            ->run();

        $bytes = (string) file_get_contents($path);
        $text = implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent($bytes)->getPages()));
        expect($bytes)->toStartWith('%PDF')
            ->and($text)->toContain('Fee posting examples', $school->name, 'P1. A charge issued', 'P10. A refund paid', 'An opening charge cancelled', '3900 Opening balance equity', 'Nu. 14,000.00', 'Dated 1 Jan 2027', 'Accountant\'s sign-off', 'the console');
    } finally {
        @unlink($path);
    }
});

it('writes each school\'s file into the directory given, and refuses one file for every school', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['school' => $school] = FeeDues::school();
    ActsInSchool::none();
    $directory = sys_get_temp_dir().'/posting-examples-'.Str::uuid7();
    mkdir($directory);

    try {
        postingExamplesCommand(['--school' => $school->slug, '--output' => $directory])->assertSuccessful()->run();
        expect(file_exists("{$directory}/posting-examples-{$school->slug}.pdf"))->toBeTrue();

        // --all-schools with a file: refused for each school, nothing written (review M5).
        postingExamplesCommand(['--all-schools' => true, '--output' => "{$directory}/one.pdf"])
            ->expectsOutputToContain('With --all-schools, --output must be a directory')
            ->assertFailed()
            ->run();
        expect(file_exists("{$directory}/one.pdf"))->toBeFalse();

        // A file that cannot be written is said in words (review N6).
        postingExamplesCommand(['--school' => $school->slug, '--output' => "{$directory}/no/such/dir.pdf"])
            ->expectsOutputToContain("The PDF could not be written to {$directory}/no/such/dir.pdf.")
            ->assertFailed()
            ->run();
    } finally {
        array_map(unlink(...), glob("{$directory}/*") ?: []);
        rmdir($directory);
    }
});

it('refuses a school with no live plan head in words', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['school' => $school] = FeeDues::school();
    FeeHead::query()->where('basis', FeeBasis::Plan)->get()->each(fn (FeeHead $head) => $head->forceFill(['archived_at' => now()])->save());
    ActsInSchool::none();

    postingExamplesCommand(['--school' => $school->slug, '--output' => sys_get_temp_dir().'/never-written.pdf'])
        ->expectsOutputToContain('no live fee head billed by plan')
        ->assertFailed()
        ->run();

    expect(file_exists(sys_get_temp_dir().'/never-written.pdf'))->toBeFalse();
});

it('refuses a school whose Books setup is not complete', function (): void {
    $school = School::factory()->create();

    postingExamplesCommand(['--school' => $school->slug, '--output' => sys_get_temp_dir().'/never-written.pdf'])
        ->expectsOutputToContain('Books setup is not complete')
        ->assertFailed()
        ->run();

    expect(file_exists(sys_get_temp_dir().'/never-written.pdf'))->toBeFalse();
});
