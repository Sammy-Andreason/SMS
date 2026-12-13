<?php

declare(strict_types=1);

namespace App\Modules\School\Database\Factories;

use App\Modules\School\ClosureKind;
use App\Modules\School\Models\SchoolClosure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolClosure>
 */
class SchoolClosureFactory extends Factory
{
    protected $model = SchoolClosure::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => 'Holiday '.self::$next++, 'kind' => ClosureKind::Holiday, 'first_day' => '2100-05-03', 'last_day' => '2100-05-03'];
    }
}
