<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Caps on code requests, and the platform-wide SMS budget. */
final class OtpLimiter
{
    private const int WINDOW_15_MIN = 900;

    private const int WINDOW_DAY = 86400;

    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * Counts this request against every cap, then throws if any is exceeded. The count happens
     * before anything else and does not depend on whether the identifier is known, so a 429
     * reveals nothing about who has an account.
     *
     * @throws TooManyCodeRequests
     */
    public function hit(Identifier $id, string $ip): void
    {
        // Hashed, not raw: RateLimiter runs htmlentities() on keys (an apostrophe becomes &#039;), so a raw
        // address can outgrow the cache table's varchar(255). Deliberate deviation from the brief's key format.
        $identifier = "otp:id:{$id->type->value}:".hash('sha256', $id->value);
        $caps = [
            "{$identifier}:15m" => [self::WINDOW_15_MIN, $this->cap('sends_per_15_min_per_identifier')],
            "{$identifier}:day" => [self::WINDOW_DAY, $this->cap('sends_per_day_per_identifier')],
            "otp:ip:{$ip}:15m" => [self::WINDOW_15_MIN, $this->cap('sends_per_15_min_per_ip')],
            "otp:ip:{$ip}:day" => [self::WINDOW_DAY, $this->cap('sends_per_day_per_ip')],
        ];

        $retryAfter = 0;

        // Hit every counter first; stopping at the first breach would make the counters depend on the order.
        foreach ($caps as $key => [$window, $max]) {
            $this->limiter->hit($key, $window);

            if ($this->limiter->attempts($key) > $max) {
                $retryAfter = max($retryAfter, $this->limiter->availableIn($key));
            }
        }

        if ($retryAfter > 0) {
            throw new TooManyCodeRequests($retryAfter);
        }
    }

    /**
     * Counts one verify-code attempt for the identifier and throws once it has had more than the cap in
     * 15 minutes. Called on every verify, before the code is looked at, whether or not a code exists: it is
     * the verify rate limit and the same cache work on every path.
     *
     * @throws TooManyCodeRequests
     */
    public function hitVerify(Identifier $id): void
    {
        $key = "otp:verify:{$id->type->value}:".hash('sha256', $id->value).':15m';

        $this->limiter->hit($key, self::WINDOW_15_MIN);

        if ($this->limiter->attempts($key) > $this->cap('verifies_per_15_min_per_identifier')) {
            throw new TooManyCodeRequests($this->limiter->availableIn($key));
        }
    }

    /**
     * Takes one SMS from today's platform-wide budget and says whether it was available.
     * Logs critical once per day, when the alarm ratio is first reached.
     */
    public function smsBudgetAvailable(): bool
    {
        // A platform-wide counter on the UTC day, not a school's business date, so SchoolClock does not apply.
        $day = now('UTC')->format('Y-m-d');
        $key = "otp:sms:{$day}";
        $budget = $this->cap('sms_otp_daily_budget');

        Cache::add($key, 0, self::WINDOW_DAY * 2);
        $used = Cache::increment($key);
        $used = is_int($used) ? $used : $budget + 1;

        $ratio = config('identity.sms_otp_budget_alarm_ratio');
        $ratio = is_numeric($ratio) ? (float) $ratio : 0.8;

        if ($used >= $budget * $ratio && Cache::add("otp:sms:alarm:{$day}", true, self::WINDOW_DAY * 2)) {
            Log::critical('OTP SMS budget alarm ratio reached.', ['used' => $used, 'budget' => $budget, 'day' => $day]);
        }

        return $used <= $budget;
    }

    private function cap(string $name): int
    {
        $value = config("identity.{$name}");

        return is_numeric($value) ? (int) $value : 0;
    }
}
