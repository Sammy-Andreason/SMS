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
    // Controller ruling (Task 7): verify-code lockout per identifier.
    'verifies_per_15_min_per_identifier' => 10,
    'sms_otp_daily_budget' => 1000,
    'sms_otp_budget_alarm_ratio' => 0.8,
];
