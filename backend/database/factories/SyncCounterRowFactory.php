<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Sync\SyncCounterRow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A counter of its own stream, at 0 (nothing handed out yet).
 *
 * @extends Factory<SyncCounterRow>
 */
class SyncCounterRowFactory extends Factory
{
    protected $model = SyncCounterRow::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['stream' => 'stream.'.self::$next++, 'value' => 0];
    }
}
