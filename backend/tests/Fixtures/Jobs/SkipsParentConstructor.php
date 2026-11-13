<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Platform\Tenancy\Jobs\PlatformJob;

/** Canary: its constructor never calls parent::__construct(), so afterCommit is never set. */
final class SkipsParentConstructor extends PlatformJob
{
    public function __construct(public readonly string $note) {}

    public function handle(): void {}
}
