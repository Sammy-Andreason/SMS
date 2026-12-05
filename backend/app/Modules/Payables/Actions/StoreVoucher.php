<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Payables\Documents\VoucherPdf;
use App\Modules\Payables\Jobs\RenderVoucherJob;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * Stores a payment's voucher PDF (design 8.2; plan E3), as Fees' RenderReceipt stores a receipt: right after the
 * payment commits (PayBills asks for it after its commit), rendered (Documents\VoucherPdf), put in the school's files,
 * and named on the payment (`voucher_file_id`, set once). handle() never throws: if rendering or storing fails, the
 * payment stands, the failure is reported, and RenderVoucherJob tries again later; the payment's page shows the voucher
 * from its rows meanwhile.
 *
 * store() is the work itself, and throws (the job's retry; the page's Open voucher when none is stored yet). It renders
 * before it locks anything, then locks the payment's row FOR UPDATE (bill_payments keeps UPDATE) and stores the file
 * only while none is named, so two renders at once (a request and a retry, a double submit) store one file.
 */
final readonly class StoreVoucher
{
    /** The module key the vouchers are stored under. */
    public const string MODULE = 'payables';

    public function __construct(private VoucherPdf $pdf, private FileStore $files) {}

    public function handle(BillPayment $payment): void
    {
        try {
            $this->store($payment);
        } catch (Throwable $e) {
            report(ScrubbedFailure::of("Voucher of bill payment [{$payment->id}]", $e));
            RenderVoucherJob::dispatch($payment->id);
        }
    }

    /**
     * Whether the signed-in user may store a voucher not stored yet (store()): one who records payments
     * (payables.bill.pay) or decides them (payables.bill.approve). The payment's page asks it before it offers to.
     */
    public static function mayStore(): bool
    {
        return AccessContext::currentCan(PayablesPermission::BILL_PAY) || AccessContext::currentCan(PayablesPermission::BILL_APPROVE);
    }

    /**
     * The payment's stored voucher, rendered and stored now when it has none. $payment is told its file, so a second
     * call on the same model renders nothing. A voided payment with none stays without one (null): a voucher rendered
     * after its void would be no original.
     */
    public function store(BillPayment $payment): ?StoredFile
    {
        if ($payment->voucher_file_id !== null) {
            return StoredFile::query()->findOrFail($payment->voucher_file_id);
        }
        if ($payment->voided_at !== null) {
            return null;
        }

        // A reader of the books writes nothing: only one who records or decides payments stores a voucher (a job, with
        // nobody signed in, stores what its payment's recorder could not).
        if (AccessContext::current() !== null && ! self::mayStore()) {
            throw new AuthorizationException;
        }
        $bytes = $this->pdf->render($payment);
        $file = Transactions::run(function () use ($payment, $bytes): ?StoredFile {
            $row = BillPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($row->voucher_file_id !== null) {
                // Another render stored it first: that file is the voucher.
                return StoredFile::query()->findOrFail($row->voucher_file_id);
            }
            if ($row->voided_at !== null) {
                // Voided while this rendered: nothing is stored.
                return null;
            }
            $stored = $this->files->putGenerated($bytes, self::MODULE, 'application/pdf', VoucherPdf::fileName($row));
            $row->voucher_file_id = $stored->id;
            $row->save();

            return $stored;
        });
        if ($file === null) {
            return null;
        }
        $payment->voucher_file_id = $file->id;
        $payment->syncOriginalAttribute('voucher_file_id');

        return $file;
    }
}
