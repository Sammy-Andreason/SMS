<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Audit\AuditVia;
use App\Platform\Audit\Models\AuditEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditEvent>
 */
class AuditEventFactory extends Factory
{
    protected $model = AuditEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['occurred_at' => now(), 'via' => AuditVia::Console, 'action' => 'factory.made'];
    }
}
