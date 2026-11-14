<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A validated import of no rows, uploaded by a new user.
 *
 * @extends Factory<StudentImport>
 */
class StudentImportFactory extends Factory
{
    protected $model = StudentImport::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uploaded_by_user_id' => User::factory(),
            'status' => StudentImportStatus::Validated,
            'rows' => [],
            'errors' => [],
            'summary' => ['students' => 0, 'guardians_new' => 0, 'guardians_reused' => 0],
        ];
    }
}
