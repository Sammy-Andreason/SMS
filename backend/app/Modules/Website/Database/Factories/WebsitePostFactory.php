<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PostKind;
use App\Modules\Website\PublishStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft news post with no cover; published() publishes it. A post with a cover is made through SavePost.
 *
 * @extends Factory<WebsitePost>
 */
class WebsitePostFactory extends Factory
{
    protected $model = WebsitePost::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $n = self::$next++;

        return [
            'kind' => PostKind::News,
            'title' => 'Post '.$n,
            'slug' => 'post-'.$n,
            'shown_on' => '2026-11-01',
            'summary' => 'A short summary.',
            'body_source' => 'The article.',
            'body_html' => '<p>The article.</p>',
            'cover_photo_id' => null,
            'job_type' => null,
            'apply_by' => null,
            'status' => PublishStatus::Draft,
            'published_at' => null,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => ['status' => PublishStatus::Published, 'published_at' => now()]);
    }
}
