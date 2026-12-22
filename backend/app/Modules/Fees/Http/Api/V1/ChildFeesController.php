<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http\Api\V1;

use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Http\Api\V1\Resources\ChildFeesResource;
use App\Modules\Fees\Http\Api\V1\Resources\ChildPaymentResource;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Queries\ChildFees;
use App\Modules\People\Models\Student;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Files\FileStore;
use App\Platform\Http\CursorPage;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * A parent's view of one child's fees in the app (F3; P7 to P9): the figures and dues, the payments, and a receipt.
 * Every route answers 404 for a student who is not one of the caller's current children (ChildGuard).
 */
#[Group('Fees')]
final class ChildFeesController
{
    /** How long a receipt link opens the file, in minutes (P10). */
    public const int RECEIPT_LINK_MINUTES = 5;

    /**
     * My child's fees.
     *
     * What is owed, overdue and paid, and the advance held, with the dues behind them: this academic year's charges
     * and any earlier one still owed, by due day. Amounts are ngultrum with two decimals.
     *
     * @throws Problem 404 resource.not_found
     *
     * @response array{summary: array{owed: string, overdue: string, paid: string, advance: string}, dues: list<array{charge_id: string, description: string, head: string, amount: string, paid: string, owed: string, due_on: string, status: 'paid'|'due'|'part_paid'|'overdue', discount: array{amount: string, by: string, text: string}|null}>}
     */
    public function show(School $school, Student $student, SchoolClock $clock): ChildFeesResource
    {
        ChildGuard::check($student);
        $today = $clock->today();
        $dues = ChildFees::dues($student, $today);

        return new ChildFeesResource(['summary' => ChildFees::summary($student, $today, $dues), 'dues' => $dues]);
    }

    /**
     * My child's payments.
     *
     * The child's part of each payment, newest first, voided ones included (marked). `covers_other_children` says
     * the payment paid for another child too; `receipt_available` whether the receipt route gives a link.
     *
     * @throws Problem 404 resource.not_found
     *
     * @response array{data: list<array{payment_id: string, receipt_no: string, received_on: string, method: string, journal_number: string|null, amount: string, payment_amount: string, covers_other_children: bool, voided: bool, receipt_available: bool}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function payments(Request $request, School $school, Student $student): JsonResponse
    {
        ChildGuard::check($student);
        $request->attributes->set(ChildPaymentResource::MY_CHILDREN, ChildGuard::children());

        return CursorPage::respond(ChildFees::paymentLines($student), $request, ChildPaymentResource::class, newestFirst: true);
    }

    /**
     * A receipt.
     *
     * A link to the payment's receipt PDF that opens without a token for five minutes. Refused for a voided payment
     * (`fees.receipt_voided`) and for a payment that also paid for a child who is not mine (`fees.receipt_shared`):
     * ask the school office for a copy. A receipt not ready yet answers 503 `fees.receipt_not_ready`: try again.
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 fees.receipt_voided
     * @throws Problem 409 fees.receipt_shared
     * @throws Problem 503 fees.receipt_not_ready
     *
     * @response array{url: string, expires_at: string}
     */
    public function receipt(School $school, Student $student, FeePayment $payment, RenderReceipt $render, FileStore $files): JsonResponse
    {
        ChildGuard::check($student);
        // Not the child's payment, or one with no receipt (an opening credit or a payment from the security deposit: no
        // money received, ruling C-16): not found under this child.
        if (! $payment->hasReceipt() || ! $payment->lines->contains(fn (FeePaymentLine $line): bool => $line->student_id === $student->id)) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }
        $blocker = ChildFees::receiptBlocker($payment, ChildGuard::children());
        if ($blocker !== null) {
            throw new Problem(409, $blocker);
        }

        try {
            $file = $render->store($payment);
        } catch (Throwable $e) {
            report(ScrubbedFailure::of("Receipt of payment [{$payment->id}] for the app", $e));

            throw new Problem(503, ProblemCodes::FEES_RECEIPT_NOT_READY);
        }
        if ($file === null) {
            // Voided while it rendered: nothing was stored.
            throw new Problem(409, ProblemCodes::FEES_RECEIPT_VOIDED);
        }

        $url = $files->appUrl($file, self::RECEIPT_LINK_MINUTES);
        // The link's own expiry, so the two never disagree.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $expires = is_numeric($query['expires'] ?? null) ? (int) $query['expires'] : now()->addMinutes(self::RECEIPT_LINK_MINUTES)->getTimestamp();

        return new JsonResponse(['url' => $url, 'expires_at' => CarbonImmutable::createFromTimestampUTC($expires)->toIso8601String()]);
    }
}
