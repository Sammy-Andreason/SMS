<?php

declare(strict_types=1);

return [
    // Off: the platform sends no SMS (SmsSwitch). Sign-in is by email alone and no screen speaks of SMS.
    'enabled' => (bool) env('SMS_ENABLED', false),

    // `log` writes texts to the `sms` log channel. A real gateway driver is added later.
    'driver' => env('SMS_DRIVER', 'log'),

    // D31: a school whose cap the platform owner has not set may send this many SMS messages a month per active
    // student (ruling R3; a long text is one message of several segments). Login codes never count.
    'default_cap_per_active_student' => 3,

    // What one SMS segment (the unit a gateway bills) costs, in chhetrum, recorded on each delivery and in the
    // school's monthly usage. Who pays
    // for SMS is still open (ARCHITECTURE 8a), so it is 0 until the gateway's price is known.
    'segment_cost_amount' => (int) env('SMS_SEGMENT_COST_AMOUNT', 0),
];
