<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\HighApprovers;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\SettingGuard;
use App\Platform\Settings\Settings;

/**
 * Payables' guard of its two bill limits (pilot plan B1.2; spec 3.1, 3.3; R49), called by SaveSetting under the
 * settings lock, so it compares what will be stored: a limit it was not handed is read fresh.
 *
 * - The principal's limit, when set, is above the approval limit: refused on the principal's limit when it is being
 *   set, on the approval limit when that alone moves.
 * - Raising or clearing a principal's limit that is set needs payables.bill.approve_high on the saver's own access, so
 *   the principal (who may save money settings) cannot lift the tier above himself and then approve (review C1).
 *   Lowering it, and setting it for the first time, is free to whoever may save money settings.
 * - Setting it to a figure needs a live holder of payables.bill.approve_high (HighApprovers), or bills above it could
 *   never be decided.
 */
final readonly class BillLimitsGuard implements SettingGuard
{
    public function __construct(private HighApprovers $highApprovers) {}

    public function check(array $values, Settings $settings): void
    {
        $setsPrincipal = array_key_exists(Bill::PRINCIPAL_LIMIT_SETTING, $values);
        if (! $setsPrincipal && ! array_key_exists(Bill::APPROVAL_LIMIT_SETTING, $values)) {
            return;
        }

        $storedPrincipal = $settings->fresh(Bill::PRINCIPAL_LIMIT_SETTING)->moneyOrNull(Bill::PRINCIPAL_LIMIT_SETTING)?->chhetrum;
        $principal = $setsPrincipal ? self::chhetrum($values[Bill::PRINCIPAL_LIMIT_SETTING]) : $storedPrincipal;
        $approval = array_key_exists(Bill::APPROVAL_LIMIT_SETTING, $values)
            ? self::chhetrum($values[Bill::APPROVAL_LIMIT_SETTING])
            : $settings->fresh(Bill::APPROVAL_LIMIT_SETTING)->money(Bill::APPROVAL_LIMIT_SETTING)->chhetrum;

        if ($principal !== null && $approval !== null && $principal <= $approval) {
            throw $setsPrincipal
                ? new FieldError(Bill::PRINCIPAL_LIMIT_SETTING, 'payables.bill.principal_limit.not_above_approval_limit')
                : new FieldError(Bill::APPROVAL_LIMIT_SETTING, 'payables.bill.approval_limit.not_below_principal_limit');
        }

        if (! $setsPrincipal) {
            return;
        }

        $lifted = $storedPrincipal !== null && ($principal === null || $principal > $storedPrincipal);
        if ($lifted && ! AccessContext::currentCan(PayablesPermission::BILL_APPROVE_HIGH)) {
            throw new FieldError(Bill::PRINCIPAL_LIMIT_SETTING, 'payables.bill.principal_limit.raise_needs_high_approver');
        }

        if ($principal !== null && ! $this->highApprovers->exist()) {
            throw new FieldError(Bill::PRINCIPAL_LIMIT_SETTING, 'payables.bill.principal_limit.no_high_approver');
        }
    }

    /** A money setting's value as SaveSetting checked it: chhetrum, or null for a nullable one cleared. */
    private static function chhetrum(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
