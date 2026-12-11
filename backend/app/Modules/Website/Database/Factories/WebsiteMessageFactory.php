<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\MessageKind;
use App\Modules\Website\Models\WebsiteMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebsiteMessage>
 */
class WebsiteMessageFactory extends Factory
{
    protected $model = WebsiteMessage::class;

    /**
     * An unhandled contact message, emailed, reachable by email.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => MessageKind::Contact,
            'name' => 'Pema Wangmo',
            'email' => 'pema@example.test',
            'phone' => null,
            'child_name' => null,
            'grade' => null,
            'message' => 'When does the new term start?',
            'noticed' => true,
            'suspected_spam' => false,
        ];
    }

    /** An admission enquiry for $child in $grade. */
    public function enquiry(string $child = 'Karma Wangmo', string $grade = 'Grade 1'): self
    {
        return $this->state(['kind' => MessageKind::Enquiry, 'child_name' => $child, 'grade' => $grade]);
    }
}
