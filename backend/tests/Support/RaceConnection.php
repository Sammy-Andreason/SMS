<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Database\Transactions;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A race between two real connections, outside the test's wrapping transaction (which would hide one side's work
 * from the other). open() points the default connection at `race_a`, a copy of it with no wrapper, so what it writes
 * is committed; close() deletes that school's rows again and returns to the wrapped connection. The other side is a
 * RaceHolder process.
 */
final class RaceConnection
{
    public const string NAME = 'race_a';

    private static ?string $original = null;

    public static function open(): void
    {
        if (self::$original !== null) {
            throw new LogicException('A race connection is already open.');
        }

        self::$original = DB::getDefaultConnection();
        config(['database.connections.'.self::NAME => config('database.connections.'.self::$original)]);
        DB::setDefaultConnection(self::NAME);
        // No wrapping transaction here, so the caller's own transaction starts at level 1.
        Transactions::useTestBaseline(0);
    }

    /** @return array<mixed> the connection settings, for a RaceHolder */
    public static function settings(): array
    {
        $settings = config('database.connections.'.self::NAME);

        return is_array($settings) ? $settings : throw new LogicException('Open the race connection first.');
    }

    /**
     * Deletes what the race committed for $school ($deleteRows runs as that school), then the school, and returns
     * to the wrapped connection.
     *
     * @param  Closure(): mixed  $deleteRows
     */
    public static function close(?School $school, Closure $deleteRows): void
    {
        $original = self::$original ?? throw new LogicException('No race connection is open.');

        try {
            if ($school instanceof School) {
                DB::setDefaultConnection(self::NAME);
                while (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                $current = app(CurrentSchool::class);
                $current->set($school);
                // Every committed staff member has an insert-only break-switch row, which blocks deleting them.
                ActsInSchool::purgeBreakSwitches($school);
                $deleteRows();
                // The school's settings (the switch-over date booksOf sets) go with it.
                SchoolSetting::query()->get()->each(fn (SchoolSetting $setting) => $setting->delete());
                $current->clear();
                ActsInSchool::purgeAudit($school);
                ActsInSchool::purgeRoles($school);
                $school->delete();
            }
        } finally {
            DB::setDefaultConnection($original);
            Transactions::useTestBaseline(DB::transactionLevel());
            DB::purge(self::NAME);
            self::$original = null;
        }
    }
}
