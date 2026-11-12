<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Too many code requests or verify attempts. Rendered as 429 auth.too_many_requests with Retry-After; thrown the same way for known and unknown identifiers. */
final class TooManyCodeRequests extends TooManyRequestsHttpException
{
    public function __construct(int $retryAfterSeconds)
    {
        parent::__construct(max(1, $retryAfterSeconds), __('auth.too_many_code_requests'));
    }
}
