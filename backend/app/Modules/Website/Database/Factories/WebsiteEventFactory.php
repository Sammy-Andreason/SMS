<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\EventType;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\PublishStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft one-day school event; published() publishes it.
 *
 * @extends Factory<WebsiteEvent>
 */
class WebsiteEventFactory extends Factory
{
    protected $model = WebsiteEvent::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $n = self::$next++;

        return [
            'title' => 'Event '.$n,
            'slug' => 'event-'.$n,
            'starts_on' => '2027-03-01',
            'ends_on' => null,
            'starts_at' => null,
            'place' => null,
            'type' => EventType::School,
            'note' => null,
            'status' => PublishStatus::Draft,
            'published_at' => null,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => ['status' => PublishStatus::Published, 'published_at' => now()]);
    }
}
