<?php

declare(strict_types=1);

namespace App\Modules\School\Database\Factories;

use App\Modules\School\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subject>
 */
class SubjectFactory extends Factory
{
    protected $model = Subject::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => 'Subject '.self::$next++, 'code' => null, 'archived_at' => null];
    }
}
