<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\OpeningEntry;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A posting of the opening journal by a new user, now, with no journal (tests only).
 *
 * @extends Factory<OpeningEntry>
 */
class OpeningEntryFactory extends Factory
{
    protected $model = OpeningEntry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['posted_by_user_id' => User::factory(), 'posted_at' => now()];
    }
}
