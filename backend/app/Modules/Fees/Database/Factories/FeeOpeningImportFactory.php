<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\OpeningImportStatus;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A validated opening balances import of no rows, uploaded by a new user.
 *
 * @extends Factory<FeeOpeningImport>
 */
class FeeOpeningImportFactory extends Factory
{
    protected $model = FeeOpeningImport::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uploaded_by_user_id' => User::factory(),
            'status' => OpeningImportStatus::Validated,
            'rows' => [],
            'errors' => [],
            'summary' => ['students' => 0, 'arrears' => 0, 'owed' => 0, 'credits' => 0, 'credit' => 0],
        ];
    }
}
