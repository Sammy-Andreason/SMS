<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\Documents\DepositReceiptPdf;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;

/*
 * The security deposit receipt (pilot plan B2.2b; spec 4.1: "The parent gets a deposit receipt"): A5, on the fee
 * receipt's frame; rendered when asked and never stored (R23); a voided deposit's marked VOID, its number kept.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The PDF's text with every run of white space one space, so a sentence the A5 page wraps reads whole. */
function drcText(string $bytes): string
{
    $text = implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent($bytes)->getPages()));

    return (string) preg_replace('/\s+/u', ' ', $text);
}

it('prints a deposit receipt with the amount in words and the refund sentence, and marks a voided one VOID', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    SchoolSetting::query()->create(['key' => PlatformSettings::ADDRESS_LINES, 'value' => ['Post Box 12', 'Thimphu']]);
    $deposit = app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->student_id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-5001', payerName: 'Dechen Dorji'));
    $files = StoredFile::query()->count();

    $bytes = app(DepositReceiptPdf::class)->render($deposit);
    // A5 portrait: 420 by 595 points.
    preg_match('/\/MediaBox\s*\[\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*\]/', $bytes, $box);
    expect([(int) round((float) ($box[3] ?? 0)), (int) round((float) ($box[4] ?? 0))])->toBe([420, 595]);

    $text = drcText($bytes);
    expect($text)
        ->toContain('Post Box 12')->toContain('Thimphu')
        ->toContain('Security deposit receipt')
        ->toContain('DEP-2026-000001')->toContain('12 Mar 2026')
        ->toContain('Pema Dorji')->toContain($pema->student->admission_no)->toContain('V · A')
        ->toContain('Nu. 12,500.00')->toContain('Ngultrum twelve thousand five hundred only')
        ->toContain('Bank transfer')->toContain('BT-5001')
        ->toContain('Dechen Dorji')
        ->toContain('Refundable when the student leaves, less damages and unpaid fees.')
        ->toContain($accountant->display_name)
        ->and(str_contains($text, 'VOID'))->toBeFalse();

    // The same receipt as a web page.
    $html = app(DepositReceiptPdf::class)->printHtml($deposit);
    expect($html)->toContain('DEP-2026-000001')->toContain('Refundable when the student leaves, less damages and unpaid fees.')
        // Rendered when asked, never stored (R23).
        ->and(StoredFile::query()->count())->toBe($files);

    app(VoidDeposit::class)->handle($deposit, 'Entered twice');
    $void = drcText(app(DepositReceiptPdf::class)->render($deposit->refresh()));
    expect($void)->toContain('VOID')
        ->toContain('DEP-2026-000001')
        ->toContain('Voided on 15 Nov 2026')->toContain('Entered twice')
        ->toContain('Nu. 12,500.00')
        ->and(app(DepositReceiptPdf::class)->printHtml($deposit))->toContain('VOID')
        ->and(StoredFile::query()->count())->toBe($files);
});
