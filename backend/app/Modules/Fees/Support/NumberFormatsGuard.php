<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Actions\MarkRefundPaid;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\SettingGuard;
use App\Platform\Settings\Settings;

/**
 * Fees' guard of its four number formats (final review C, C2), called by SaveSetting under the settings lock: none may
 * equal another (`fees.setup.number_format_taken`, on the format being saved). Receipts, payments from the security
 * deposit (a release's fees part, numbered from the deposit counter, ApproveDepositRelease) and opening credits are
 * all numbered into fee_payments.receipt_no, unique per school, so two formats alike give two counters the same
 * numbers and a later save fails on the unique index; a refund's RF- number is kept apart as well, so no two kinds of
 * document a clerk reads share a number. A setting this save does not change is read as stored.
 */
final readonly class NumberFormatsGuard implements SettingGuard
{
    public const array KEYS = [ReceiptNumbers::FORMAT, DepositNumbers::FORMAT, RecordOpeningCredit::FORMAT, MarkRefundPaid::FORMAT];

    public function check(array $values, Settings $settings): void
    {
        $formats = [];
        foreach (self::KEYS as $key) {
            $formats[$key] = array_key_exists($key, $values) ? $values[$key] : $settings->fresh($key)->string($key);
        }
        foreach (self::KEYS as $key) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            foreach ($formats as $other => $format) {
                if ($other !== $key && $format === $formats[$key]) {
                    throw new FieldError($key, 'fees.setup.number_format_taken');
                }
            }
        }
    }
}
