<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Identity\BoundUsers;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;

/**
 * What confirming and rejecting a payment claim share (ConfirmPaymentClaim, RejectPaymentClaim; P19, P22): who may
 * check it, the claim's row locked and still waiting, and the child's guardians told the outcome.
 */
final readonly class ClaimCheck
{
    public function __construct(private BoundUsers $bound, private Audiences $audiences, private Notifier $notifier) {}

    /**
     * The checking clerk's user id: their access must grant $permission (AuthorizationException otherwise), and the
     * claim must not be their own (`form|fees.claim.own`). Their own is one sent by a guardian record their access
     * holds as a parent here, or one their login is bound to at all, so a link to the child ended since changes
     * nothing (P73).
     */
    public function checker(FeePaymentClaim $claim, string $permission): string
    {
        $access = AccessContext::require($permission);
        $sender = $claim->sent_by_guardian_id;

        if (in_array($sender, $access->guardianIds, true) || in_array($access->userId, $this->bound->of(SubjectKind::Guardian, $sender), true)) {
            throw new FieldError('form', 'fees.claim.own');
        }

        return $access->userId;
    }

    /**
     * The claim's row read again FOR UPDATE (lock order step 0, before anything a confirm's payment locks), refused
     * when it is no longer waiting (`form|fees.claim.not_waiting`): checked by another clerk meanwhile, or before.
     * Call inside the transaction that then checks it.
     */
    public function lockWaiting(FeePaymentClaim $claim): FeePaymentClaim
    {
        $row = FeePaymentClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
        if ($row->status !== ClaimStatus::Waiting) {
            throw new FieldError('form', 'fees.claim.not_waiting');
        }

        return $row;
    }

    /**
     * Tells each current guardian of the claim's child (Audiences::familyOf, guardians only: a fee notice is the
     * parents', P22) $title and $body as the notification $type, opening the claim; inbox, push and email as each
     * has them, so a guardian with no email and no login gets the inbox row alone.
     */
    public function tell(FeePaymentClaim $claim, string $type, string $title, string $body, string $subject): void
    {
        $notice = new AppNotice($title, $body, FeePaymentClaim::TARGET_KIND, $claim->id, $claim->student_id, $subject);

        foreach ($this->audiences->familyOf($claim->student_id) as $to) {
            if ($to->kind === SubjectKind::Guardian->value) {
                $this->notifier->notify($type, $to, $notice);
            }
        }
    }
}
