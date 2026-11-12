<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\People\Models\Guardian;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Models\SchoolLogin;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tests only: real bindings are written by IdentityBinder. Creates the guardian in the current school.
 *
 * @extends Factory<SchoolLogin>
 */
class SchoolLoginFactory extends Factory
{
    protected $model = SchoolLogin::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'subject_kind' => SubjectKind::Guardian,
            'guardian_id' => Guardian::factory(),
            'matched_on' => IdentifierType::Email,
            'bound_at' => now(),
        ];
    }
}
