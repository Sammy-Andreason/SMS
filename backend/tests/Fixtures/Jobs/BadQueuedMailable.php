<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

/** Canary: a Mailable that queues itself. */
class BadQueuedMailable extends Mailable implements ShouldQueue {}
