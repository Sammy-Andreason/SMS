<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffDocument;
use App\Modules\People\StaffDocumentKind;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A contract, standing, for a staff member and a stored file made in the current school unless given. AddStaffDocument
 * is what makes a real one.
 *
 * @extends Factory<StaffDocument>
 */
class StaffDocumentFactory extends Factory
{
    protected $model = StaffDocument::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'kind' => StaffDocumentKind::Contract,
            'title' => 'Contract',
            'file_id' => fn (): string => StoredFile::factory()->createOne()->id,
            'expires_on' => null,
            'uploaded_by_user_id' => fn (): string => User::factory()->createOne()->id,
        ];
    }
}
