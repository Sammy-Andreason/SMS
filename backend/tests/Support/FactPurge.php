<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Database\BlueprintMacros;
use Illuminate\Database\ConnectionInterface;

/**
 * The owner's purge setting of insert-only tables (BlueprintMacros::PURGE_FACTS), for the tests that probe it. It is
 * named only here, in ActsInSchool::purgeFacts and in BlueprintMacros (architecture test).
 */
final class FactPurge
{
    /** Turns the setting on for $connection's current transaction. */
    public static function on(ConnectionInterface $connection): void
    {
        $connection->select('select set_config(?, ?, true)', [BlueprintMacros::PURGE_FACTS, 'on']);
    }

    /** The setting as $connection sees it now ('' when unset). */
    public static function value(ConnectionInterface $connection): string
    {
        $value = $connection->scalar('select coalesce(current_setting(?, true), \'\')', [BlueprintMacros::PURGE_FACTS]);

        return is_string($value) ? $value : '';
    }
}
