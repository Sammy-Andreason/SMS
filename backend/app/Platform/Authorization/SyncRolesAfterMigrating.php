<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\Schema;

/**
 * The deploy step (plan P8): after every `migrate` that goes up, with migrations run or none pending (the migrator
 * fires NoPendingMigrations, not MigrationsEnded, then), a release's new permissions and grants reach every school's
 * roles (SyncRolePermissions). Not after a rollback or a pretend run, nor before the roles tables exist.
 *
 * NoPendingMigrations carries no options, so `migrate --pretend` with nothing pending still syncs (the sync is add-only
 * and safe to repeat).
 */
final readonly class SyncRolesAfterMigrating
{
    public function __construct(private SyncRolePermissions $sync) {}

    public function handle(MigrationsEnded|NoPendingMigrations $event): void
    {
        if ($event->method !== 'up') {
            return;
        }

        if ($event instanceof MigrationsEnded && (bool) ($event->options['pretend'] ?? false)) {
            return;
        }

        if (! Schema::hasTable('school_role_permissions')) {
            return;
        }

        $this->sync->syncEverySchool();
    }
}
