<?php

declare(strict_types=1);

return [
    // Fixed by the PRD and ARCHITECTURE section 11.
    'code_ttl_minutes' => 10,
    'max_attempts' => 5,
    'sends_per_15_min_per_identifier' => 3,

    // Builder defaults the owner may change.
    'sends_per_day_per_identifier' => 10,
    'sends_per_15_min_per_ip' => 20,
    'sends_per_day_per_ip' => 100,
    // verify-code attempts from one address: for one identifier, and for all identifiers together. There is no
    // cap per identifier alone (it would let anyone lock a known contact out); see OtpLimiter::hitVerify.
    'verifies_per_15_min_per_identifier_and_ip' => 10,
    'verifies_per_15_min_per_ip' => 30,
    'sms_otp_daily_budget' => 1000,
    'sms_otp_budget_alarm_ratio' => 0.8,
];
