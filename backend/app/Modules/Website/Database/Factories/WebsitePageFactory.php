<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\PageSchema;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A page of the current school with empty (valid) text, never published: the first PageKey the school has no row for,
 * so the route walkers can make several in one school. Keys handed out but not yet saved (count(n)->create() makes
 * every model before it saves any) are skipped too. A key given as an attribute is used as given. When the school has
 * the row already (every page has one once the Pages list was opened: EnsurePages), that row is handed back as
 * stored, unchanged: a walker needs one of the school's pages, and a second row for one page cannot exist.
 *
 * @extends Factory<WebsitePage>
 */
class WebsitePageFactory extends Factory
{
    protected $model = WebsitePage::class;

    /** @var array<string, list<string>> the keys handed out, by school id */
    private static array $handedOut = [];

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fn (): PageKey => $this->freeKey() ?? PageKey::Home,
            'published' => fn (array $attributes): array => PageSchema::blank(self::keyOf($attributes['key'])),
            'draft' => null,
            'published_at' => null,
        ];
    }

    /**
     * The school's own row for the key when it has one (stored, unchanged), else a new page.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function newModel(array $attributes = [])
    {
        $existing = isset($attributes['key']) ? WebsitePage::query()->where('key', self::keyOf($attributes['key']))->first() : null;

        return $existing ?? parent::newModel($attributes);
    }

    private function freeKey(): ?PageKey
    {
        $school = app(CurrentSchool::class)->require()->id;
        $taken = [
            ...WebsitePage::query()->get()->map(fn (WebsitePage $page): string => $page->key->value)->all(),
            ...self::$handedOut[$school] ?? [],
        ];

        foreach (PageKey::cases() as $key) {
            if (! in_array($key->value, $taken, true)) {
                self::$handedOut[$school][] = $key->value;

                return $key;
            }
        }

        return null;
    }

    private static function keyOf(mixed $key): PageKey
    {
        return $key instanceof PageKey ? $key : PageKey::from(is_string($key) ? $key : '');
    }
}
