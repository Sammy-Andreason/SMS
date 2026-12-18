<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Support\ClaimAccounts;
use App\Modules\Fees\Support\DepositAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;

/**
 * The receiving accounts of the payment proof queue (F6; P21): the bank account a parent's mBoB payment, and an MPay
 * one, is usually paid into, which Confirm then offers first. Each is an account RecordPayment takes for its method
 * (DepositAccounts::forMethod: a live bank account), or null (none set: the clerk picks each time). Needs the
 * settings' own permission (fees.setup.manage), asked before the accounts are looked at; both are saved together
 * through SaveSetting::many, audited, or neither.
 */
final readonly class SaveClaimAccounts
{
    public function __construct(private SaveSetting $settings, private DepositAccounts $accounts) {}

    public function handle(?string $mbobAccountId, ?string $mpayAccountId): void
    {
        $values = [ClaimAccounts::SETTINGS['mbob'] => $mbobAccountId, ClaimAccounts::SETTINGS['mpay'] => $mpayAccountId];
        $this->settings->authorize(array_keys($values));

        if (! $this->takes(PaymentMethod::Mbob, $mbobAccountId)) {
            throw new FieldError('mbob_account', 'fees.claim.account_invalid');
        }
        if (! $this->takes(PaymentMethod::Mpay, $mpayAccountId)) {
            throw new FieldError('mpay_account', 'fees.claim.account_invalid');
        }

        $this->settings->many($values);
    }

    private function takes(PaymentMethod $method, ?string $accountId): bool
    {
        return $accountId === null || array_key_exists($accountId, $this->accounts->forMethod($method));
    }
}
