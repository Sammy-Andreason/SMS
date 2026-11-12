<?php

declare(strict_types=1);

return [
    // `log` writes texts to the `sms` log channel. A real gateway driver is added later.
    'driver' => env('SMS_DRIVER', 'log'),
];
