<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Console;

use App\Platform\Authorization\SyncRolePermissions;
use Illuminate\Console\Command;

/**
 * `roles:sync`: the deploy sync by hand (it also runs after every migrate, SyncRolesAfterMigrating). Every school,
 * active or not, so not a SchoolCommand (active schools only).
 */
final class SyncRolesCommand extends Command
{
    protected $name = 'roles:sync';

    protected function configure(): void
    {
        parent::configure();

        $this->setDescription(__('console.roles_sync_description'));
    }

    public function handle(SyncRolePermissions $sync): int
    {
        $this->components->info(__('console.roles_synced', ['count' => $sync->syncEverySchool()]));

        return self::SUCCESS;
    }
}
