<?php

declare(strict_types=1);

namespace Tests\Fixtures\Settings;

use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\SettingGuard;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * The guard of the `guarded` fixture module (Fixtures::GUARDED_MANIFEST): `guarded.low` must stay below `guarded.high`.
 * Each call is recorded with what it saw: the values it was handed, whether another connection could take the
 * school's settings lock at that moment, and what was stored then for the keys it was handed.
 */
final class FixtureSettingGuard implements SettingGuard
{
    /** @var list<array{values: array<string, mixed>, lockFree: bool, stored: array<array-key, mixed>}> */
    public static array $calls = [];

    public function check(array $values, Settings $settings): void
    {
        $school = app(CurrentSchool::class)->require()->id;
        // Outside any transaction on its own session, so a lock it took would end with the statement.
        $free = DB::connection('pgsql_owner')->selectOne('select pg_try_advisory_xact_lock(hashtext(?)) as free', ['school_settings:'.$school]);

        self::$calls[] = [
            'values' => $values,
            'lockFree' => is_object($free) && ($free->free ?? null) === true,
            'stored' => SchoolSetting::query()->whereIn('key', array_keys($values))->pluck('value', 'key')->all(),
        ];

        $low = array_key_exists('guarded.low', $values) ? $values['guarded.low'] : $settings->fresh('guarded.low')->int('guarded.low');
        $high = array_key_exists('guarded.high', $values) ? $values['guarded.high'] : $settings->fresh('guarded.high')->int('guarded.high');

        if ($low >= $high) {
            throw new FieldError(array_key_exists('guarded.low', $values) ? 'guarded.low' : 'guarded.high', 'fixture.guarded.out_of_order');
        }
    }
}
