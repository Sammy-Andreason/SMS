<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** Canary: a Notification that queues itself. */
class BadQueuedNotification extends Notification implements ShouldQueue {}
