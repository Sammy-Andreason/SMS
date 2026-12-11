<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\PageSchema;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

/**
 * A page of the current school with empty (valid) text, never published: the first PageKey the school has no row for,
 * so the route walkers can make several in one school. Keys this factory handed out but has not saved yet
 * (count(n)->create() makes every model before it saves any) are skipped too; that list lives on the factory object,
 * never across factories.
 *
 * A key the caller names is used as given, and refused (LogicException) when the school has that page already: its
 * other attributes are never dropped. Only when no key is named and every page is taken (the Pages list made them
 * all: EnsurePages) is the school's stored home page handed back, unchanged: a route walker needs one of the school's
 * pages, and a second row for one page cannot exist.
 *
 * @extends Factory<WebsitePage>
 */
class WebsitePageFactory extends Factory
{
    protected $model = WebsitePage::class;

    /** @var list<string> the keys this factory handed out */
    private array $handedOut = [];

    /** How many models of this factory found every key taken, each to be the stored home page. */
    private int $exhausted = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fn (): PageKey => $this->freeKey(),
            'published' => fn (array $attributes): array => PageSchema::blank(self::keyOf($attributes['key'])),
            'draft' => null,
            'published_at' => null,
        ];
    }

    /**
     * A new page; the stored home page for a model that found every key taken; refused for a named key that is taken.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function newModel(array $attributes = [])
    {
        $key = isset($attributes['key']) ? self::keyOf($attributes['key']) : null;
        $existing = $key === null ? null : WebsitePage::query()->where('key', $key)->first();
        if ($existing === null) {
            return parent::newModel($attributes);
        }

        if ($key === PageKey::Home && $this->exhausted > 0) {
            $this->exhausted--;

            return $existing;
        }

        throw new LogicException("The school already has its {$existing->key->value} page; load the stored row instead of making one.");
    }

    private function freeKey(): PageKey
    {
        app(CurrentSchool::class)->require();
        $taken = [
            ...WebsitePage::query()->get()->map(fn (WebsitePage $page): string => $page->key->value)->all(),
            ...$this->handedOut,
        ];

        foreach (PageKey::cases() as $key) {
            if (! in_array($key->value, $taken, true)) {
                $this->handedOut[] = $key->value;

                return $key;
            }
        }

        $this->exhausted++;

        return PageKey::Home;
    }

    private static function keyOf(mixed $key): PageKey
    {
        return $key instanceof PageKey ? $key : PageKey::from(is_string($key) ? $key : '');
    }
}
