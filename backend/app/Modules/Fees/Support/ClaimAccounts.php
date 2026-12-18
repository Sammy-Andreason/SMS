<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\PaymentMethod;
use App\Platform\Settings\Settings;

/**
 * The bank account a parent's mBoB or MPay payment is usually paid into (P21): the settings
 * `fees.claims.mbob_account` and `fees.claims.mpay_account`, which the claims queue offers as the account to confirm
 * a claim into. The clerk may always choose another; ConfirmPaymentClaim takes the account it is given.
 */
final readonly class ClaimAccounts
{
    /** The setting that names each method's account; a method parents cannot claim by has none. */
    public const array SETTINGS = [
        'mbob' => 'fees.claims.mbob_account',
        'mpay' => 'fees.claims.mpay_account',
    ];

    public function __construct(private Settings $settings, private DepositAccounts $accounts) {}

    /**
     * The account set for $method, or null: when it is not set, when $method is not mBoB or MPay, and when the account
     * set is no longer one RecordPayment takes for $method (archived since, or not a bank account).
     */
    public function defaultFor(PaymentMethod $method): ?string
    {
        $key = self::SETTINGS[$method->value] ?? null;
        $account = $key === null ? null : $this->settings->get($key);

        return is_string($account) && array_key_exists($account, $this->accounts->forMethod($method)) ? $account : null;
    }
}
