<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http\Api\V1;

use App\Modules\Fees\Actions\SendPaymentClaim;
use App\Modules\Fees\Http\Api\V1\Resources\ClaimResource;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\CreatesWithClientId;
use App\Platform\Http\CursorPage;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * A parent's payment proof in the app (F4): sending a claim for one of their children, and that child's claims. Every
 * route answers 404 for a student who is not one of the caller's current children (ChildGuard).
 */
#[Group('Fees')]
final class ClaimsController
{
    use CreatesWithClientId;

    /**
     * Send payment proof.
     *
     * A screenshot of an mBoB or MPay payment and its journal number, for accounts to check against the bank. Sent as
     * multipart form data. A journal number already used for a payment, or on a claim still waiting, is refused with
     * 409 `fees.duplicate_journal_number` and only the day it was first used (`first_used_on`). With the phone's `id`
     * (UUIDv7) a retry answers 200 with the same claim; an id another claim holds is 409 `resource.id_conflict`.
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 fees.duplicate_journal_number
     * @throws Problem 409 resource.id_conflict
     * @throws Problem 422 validation.failed
     *
     * @requestMediaType multipart/form-data
     */
    #[Response(201, 'The claim, waiting for accounts.', type: "array{id: string, amount: string, method: string, journal_number: string, paid_on: string, note: string|null, status: 'waiting'|'confirmed'|'rejected'|'already_recorded', sent_at: string, receipt_no: string|null, payment_voided: bool, reject_reason: string|null}")]
    #[Response(200, 'A retry with an id already used for this child\'s claim: that claim, as it stands.', type: "array{id: string, amount: string, method: string, journal_number: string, paid_on: string, note: string|null, status: 'waiting'|'confirmed'|'rejected'|'already_recorded', sent_at: string, receipt_no: string|null, payment_voided: bool, reject_reason: string|null}")]
    #[Response(409, 'The journal number was already used: only the day it was first used.', type: 'array{type: string, title: string, status: int, code: string, detail: string, first_used_on: string}')]
    #[BodyParameter('id', 'The phone\'s id for the claim (UUIDv7).', type: 'string')]
    #[BodyParameter('amount', 'Ngultrum, up to two decimals: what was paid.', required: true, type: 'string')]
    #[BodyParameter('method', 'mbob or mpay.', required: true, type: "'mbob'|'mpay'")]
    #[BodyParameter('journal_number', 'The bank\'s journal number: 5 to 12 digits, spaces and dashes allowed.', required: true, type: 'string')]
    #[BodyParameter('paid_on', 'Y-m-d: not after today, at most 120 days back.', required: true, type: 'string')]
    #[BodyParameter('screenshot', 'The payment screenshot: a JPEG, PNG or WebP picture.', required: true, type: 'string', format: 'binary')]
    #[BodyParameter('note', 'Up to 500 characters.', type: 'string')]
    public function store(Request $request, School $school, Student $student, SendPaymentClaim $send): JsonResponse
    {
        ChildGuard::check($student);
        /** @var array<string, mixed> $input */
        $input = $request->only(['amount', 'method', 'journal_number', 'paid_on', 'note']);
        $screenshot = $request->file('screenshot');
        $screenshot = $screenshot instanceof UploadedFile ? $screenshot : null;

        // One transaction: a refusal after the screenshot was stored takes its `files` row back with it.
        return Transactions::run(function () use ($request, $student, $send, $input, $screenshot): JsonResponse {
            // A retry is the family's own for this child: anyone else's create with that id learns nothing of the claim
            // (the trait would answer it before fill() runs).
            $id = $request->input('id');
            $existing = is_string($id) && Str::isUuid($id) ? FeePaymentClaim::query()->find(strtolower($id)) : null;
            if ($existing !== null && ($existing->student_id !== $student->id || ! in_array($existing->sent_by_guardian_id, AccessContext::current()->guardianIds ?? [], true))) {
                throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
            }

            $claim = null;
            try {
                return $this->createWithClientId($request, FeePaymentClaim::class, ClaimResource::class, function (FeePaymentClaim $new) use ($send, $student, $input, $screenshot, &$claim): void {
                    $send->fill($new, $student, $input, $screenshot);
                    $claim = $new;
                });
            } catch (UniqueConstraintViolationException $e) {
                // Another waiting claim with the number was saved at the same moment.
                $send->refuseTaken($e, $claim);
            }
        });
    }

    /**
     * My child's payment proof.
     *
     * The claims sent for the child, newest first, with where each stands: waiting, confirmed (with its receipt, and
     * whether that payment was voided since), rejected (with the reason), or already recorded (rejected because the
     * payment was already recorded for the child: with the reason and, while that payment stands, its receipt).
     *
     * @throws Problem 404 resource.not_found
     *
     * @response array{data: list<array{id: string, amount: string, method: string, journal_number: string, paid_on: string, note: string|null, status: 'waiting'|'confirmed'|'rejected'|'already_recorded', sent_at: string, receipt_no: string|null, payment_voided: bool, reject_reason: string|null}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(Request $request, School $school, Student $student): JsonResponse
    {
        ChildGuard::check($student);

        return CursorPage::respond(FeePaymentClaim::query()->where('student_id', $student->id)->with(['payment', 'recordedPayment']), $request, ClaimResource::class, newestFirst: true);
    }
}
