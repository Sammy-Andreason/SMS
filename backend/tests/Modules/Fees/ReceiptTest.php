<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Actions\ReprintReceipt;
use App\Modules\Fees\Documents\ReceiptPdf;
use App\Modules\Fees\Jobs\RenderDocumentJob;
use App\Modules\Fees\Models\FeePayment;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Smalot\PdfParser\Parser;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * The receipt (D29, design 8.2): an A5 PDF rendered right after the payment commits and stored once
 * (receipt_file_id, N4); a reprint is that stored file, audited; a failed render leaves the payment standing and
 * queues RenderDocumentJob, which renders it later in the payment's school.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The PDF's text, every page. */
function receiptText(string $bytes): string
{
    return implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent($bytes)->getPages()));
}

/** The files disk made to refuse every write (a full or unreachable disk). */
function breakTheFilesDisk(): void
{
    config(['filesystems.disks.broken' => ['driver' => 'local', 'root' => '/dev/null/nowhere', 'throw' => false], 'files.disk' => 'broken']);
}

it('a reprint is the stored file', function (): void {
    ['pema' => $pema, 'school' => $school] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);

    app(RenderReceipt::class)->handle($payment);
    $stored = StoredFile::query()->findOrFail($payment->refresh()->receipt_file_id);
    $bytes = app(FileStore::class)->contents($stored);
    expect($bytes)->toStartWith('%PDF-')->and($stored->mime)->toBe('application/pdf')->and($stored->original_name)->toBe('RCT-2026-000001.pdf');

    // Rendering again (a retry that raced the first) keeps the first file: it is set once.
    Carbon::setTestNow('2026-11-15 11:00:00');
    app(RenderReceipt::class)->handle($payment);
    expect($payment->refresh()->receipt_file_id)->toBe($stored->id);

    $reprint = app(ReprintReceipt::class)->handle($payment) ?? throw new LogicException('A standing payment\'s reprint is its stored file.');
    expect($reprint->id)->toBe($stored->id)
        ->and(app(FileStore::class)->contents($reprint))->toBe($bytes);
    $event = AuditEvent::query()->where('action', ReprintReceipt::AUDIT)->sole();
    expect($event->subject_id)->toBe($payment->id)
        ->and($event->after)->toMatchArray(['receipt_no' => 'RCT-2026-000001', 'file_id' => $stored->id]);

    // A payment whose render failed is rendered by its first reprint, then reprinted from the store.
    $second = FeePayments::record([[$pema->student_id, 100]], ref: 'MB-2');
    $first = app(ReprintReceipt::class)->handle($second);
    expect($second->refresh()->receipt_file_id)->toBe($first?->id)
        ->and(app(ReprintReceipt::class)->handle($second)?->id)->toBe($first?->id)
        ->and(AuditEvent::query()->where('action', ReprintReceipt::AUDIT)->count())->toBe(3);
    expect($school->id)->toBe($stored->school_id);
});

it('the receipt shows the amount in words and the balance still owed', function (): void {
    ['pema' => $pema, 'section' => $section, 'accountant' => $accountant] = FeePayments::school();
    SchoolSetting::query()->create(['key' => PlatformSettings::ADDRESS_LINES, 'value' => ['Post Box 12', 'Thimphu']]);
    $karma = FeeEnrolments::enrol($section, 'Karma');
    // Karma owes nothing yet: his part is all advance.
    $payment = FeePayments::record([[$pema->student_id, 10_000], [$karma->student_id, 500]]);
    $pemaNo = $pema->student->admission_no;

    $bytes = app(ReceiptPdf::class)->render($payment);
    $text = receiptText($bytes);

    // A5 portrait: 420 by 595 points.
    preg_match('/\/MediaBox\s*\[\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*\]/', $bytes, $box);
    expect([(int) round((float) ($box[3] ?? 0)), (int) round((float) ($box[4] ?? 0))])->toBe([420, 595]);

    expect($text)
        ->toContain('Post Box 12')->toContain('Thimphu')
        ->toContain('RCT-2026-000001')->toContain('12 Mar 2026')
        ->toContain('Pema Dorji')->toContain($pemaNo)->toContain('V · A')->toContain('Karma Dorji')
        ->toContain('Nu. 10,500.00')->toContain('Ngultrum ten thousand five hundred only')
        ->toContain('mBoB')->toContain('MB-1001')
        // What it paid for, by head and month; the rest held in advance.
        ->toContain('Tuition, March 2026')->toContain('Nu. 10,000.00')->toContain('Nu. 500.00')
        // The balance still owed after it: Pema's March tuition less what she paid.
        ->toContain('Nu. 4,000.00')
        ->toContain($accountant->display_name);
    expect(str_contains($text, __('fees.receipt.advance')))->toBeTrue();
});

it('a failed render leaves the payment and queues a retry', function (): void {
    ['pema' => $pema, 'school' => $school] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    $disk = config('files.disk');
    breakTheFilesDisk();
    Queue::fake();

    app(RenderReceipt::class)->handle($payment);

    expect(FeePayment::query()->whereKey($payment->id)->sole()->receipt_file_id)->toBeNull();
    Queue::assertPushed(RenderDocumentJob::class, fn (RenderDocumentJob $job): bool => $job->paymentId === $payment->id && $job->schoolId === $school->id);

    // The disk is back: the job renders it and stores it, once; run again, it does nothing.
    config(['files.disk' => $disk]);
    ActsInSchool::none();
    inSchool($school, fn () => (new RenderDocumentJob($payment->id))->handle(app(RenderReceipt::class)));
    inSchool($school, fn () => (new RenderDocumentJob($payment->id))->handle(app(RenderReceipt::class)));

    $fileId = inSchool($school, fn (): ?string => FeePayment::query()->whereKey($payment->id)->sole()->receipt_file_id);
    expect($fileId)->not->toBeNull()
        ->and(inSchool($school, fn (): int => StoredFile::query()->count()))->toBe(1);
});

it('the retry job renders the receipt in its own school from the queue', function (): void {
    ['pema' => $pema, 'school' => $school] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    config(['queue.default' => 'database']);
    RenderDocumentJob::dispatch($payment->id);
    ActsInSchool::none();

    expect(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true, '--tries' => 1]))->toBe(0);

    expect(inSchool($school, fn (): ?string => FeePayment::query()->whereKey($payment->id)->sole()->receipt_file_id))->not->toBeNull();
});
