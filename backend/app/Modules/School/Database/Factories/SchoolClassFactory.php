<?php

declare(strict_types=1);

namespace App\Modules\School\Database\Factories;

use App\Modules\School\Models\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolClass>
 */
class SchoolClassFactory extends Factory
{
    protected $model = SchoolClass::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $n = self::$next++;

        return ['name' => "Class {$n}", 'position' => $n, 'archived_at' => null];
    }
}
