<?php

declare(strict_types=1);

namespace App\Modules\Website\Pages;

use App\Modules\Website\PageKey;

/**
 * The boxes of each page's text, section by section, in the order the page shows them (website plan W9, design 6):
 * no free layout, only these boxes. A box's key is its dotted path in the stored content (`hero.headline`); a list's
 * items are under its path by index (`quotes.0.name`). Every page has `seo.title` and `seo.description`; the `site`
 * page's are the site's own, used by a page that leaves its own blank.
 *
 * Its labels on the staff form are `website.pages.box.{path}` (list indexes left out) under the section heading
 * `website.pages.section.{first part}`.
 */
final class PageSchema
{
    /**
     * Where a button may point: a page of the site (and two places on one), by key. Stored as the key; the code
     * builds the address (SiteUrls::target), so a typed address never reaches a link.
     */
    public const array TARGETS = [
        'home' => '/',
        'about' => '/about',
        'academics' => '/academics',
        'academies' => '/academics#academies',
        'admissions' => '/admissions',
        'enquiry' => '/admissions#inquiry',
        'events' => '/events',
        'news' => '/news',
        'gallery' => '/gallery',
        'contact' => '/contact',
    ];

    /** @return array<string, Box> the page's boxes by path, in the page's order */
    public static function for(PageKey $key): array
    {
        return match ($key) {
            PageKey::Home => [
                'hero.photo' => Box::photo('headline'),
                'hero.eyebrow' => Box::line(120),
                'hero.headline' => Box::text(120),
                'hero.subline' => Box::text(300),
                'hero.primary.label' => Box::line(40),
                'hero.primary.target' => Box::internal(),
                'hero.secondary.label' => Box::line(40),
                'hero.secondary.target' => Box::internal(),
                'stats' => Box::list(['value' => Box::line(20), 'label' => Box::line(40)], 4, 4),
                'quotes' => Box::list(['text' => Box::text(600), 'name' => Box::line(120), 'title' => Box::line(80), 'portrait' => Box::photo('name')], 1, 6),
                'why.photo' => Box::photo('heading'),
                'why.eyebrow' => Box::line(80),
                'why.heading' => Box::line(120),
                'why.text' => Box::text(1000),
                'why.points' => Box::list(['label' => Box::line(80), 'text' => Box::text(300)], 1, 6),
                'academies.heading' => Box::line(120),
                'academies.line' => Box::text(300),
                'academies.cards' => Box::list(['photo' => Box::photo('title'), 'title' => Box::line(80), 'line' => Box::text(200)], 3, 3),
                ...self::closingBand(),
                ...self::seo(),
            ],
            PageKey::About => [
                ...self::head(),
                'story.photo' => Box::photo('heading'),
                'story.eyebrow' => Box::line(80),
                'story.heading' => Box::line(120),
                'story.text' => Box::safe(5000),
                'welcome.photo' => Box::photo('name'),
                'welcome.quote' => Box::text(300),
                'welcome.message' => Box::safe(5000),
                'welcome.name' => Box::line(120),
                'welcome.title' => Box::line(80),
                'people.heading' => Box::line(120),
                'people.line' => Box::text(300),
                ...self::closingBand(),
                ...self::seo(),
            ],
            PageKey::Academics => [
                ...self::head(),
                'pbe.heading' => Box::line(120),
                'pbe.line' => Box::text(300),
                'pbe.steps' => Box::list(['title' => Box::line(80), 'text' => Box::text(400)], 4, 4),
                'curriculum.heading' => Box::line(120),
                'curriculum.line' => Box::text(300),
                'curriculum.clusters' => Box::list(['title' => Box::line(80), 'subjects' => Box::text(400), 'accent' => Box::flag()], 1, 8),
                'academies.heading' => Box::line(120),
                'academies.line' => Box::text(300),
                'academies.cards' => Box::list(['photo' => Box::photo('title'), 'title' => Box::line(80), 'text' => Box::text(400)], 3, 3),
                ...self::closingBand(),
                ...self::seo(),
            ],
            PageKey::Admissions => [
                ...self::head(),
                'steps' => Box::list(['title' => Box::line(80), 'text' => Box::text(400)], 4, 4),
                'documents.heading' => Box::line(120),
                'documents.items' => Box::list(['label' => Box::line(120), 'text' => Box::text(300)], 1, 12),
                'faq.heading' => Box::line(120),
                'faq.items' => Box::list(['question' => Box::line(200), 'answer' => Box::safe(3000)], 0, 20),
                'enquiry.heading' => Box::line(120),
                'enquiry.line' => Box::text(300),
                ...self::seo(),
            ],
            PageKey::Events => [
                ...self::head(),
                'past.heading' => Box::line(120),
                'past.line' => Box::text(300),
                ...self::seo(),
            ],
            PageKey::News, PageKey::Gallery => [
                ...self::head(),
                ...self::seo(),
            ],
            PageKey::Contact => [
                ...self::head(),
                'heading' => Box::line(120),
                'place' => Box::place(),
                'address' => Box::line(200),
                'message.heading' => Box::line(120),
                ...self::seo(),
            ],
            PageKey::Site => [
                'logo' => Box::photo('name.line1'),
                'name.line1' => Box::line(60),
                'name.line2' => Box::line(60),
                'email' => Box::email(),
                'phone' => Box::phone(),
                'facebook' => Box::url(['https']),
                'footer.line' => Box::line(200),
                'footer.address' => Box::line(200),
                'footer.copyright' => Box::line(150),
                ...self::seo(),
            ],
        };
    }

    /** @return array<mixed> the page's content with every box blank (valid: PageContent::validated keeps it) */
    public static function blank(PageKey $key): array
    {
        $content = [];
        foreach (self::for($key) as $path => $box) {
            $content = self::set($content, $path, $box->blank());
        }

        return $content;
    }

    /**
     * Every box of $content by its full path, a list's fields expanded per item (`quotes.0.portrait`), with the
     * lists themselves: what the form lays out and what the photo walks read. $content must have the schema's shape.
     *
     * @param  array<mixed>  $content
     * @return array<string, Box>
     */
    public static function expanded(PageKey $key, array $content): array
    {
        $boxes = [];
        foreach (self::for($key) as $path => $box) {
            $boxes[$path] = $box;
            if ($box->kind !== Box::LIST) {
                continue;
            }
            $items = data_get($content, $path);
            foreach (is_array($items) ? array_keys($items) : [] as $index) {
                foreach ($box->fields as $name => $field) {
                    $boxes[$path.'.'.$index.'.'.$name] = $field;
                }
            }
        }

        return $boxes;
    }

    /**
     * The photo ids $content holds, by the path of their box.
     *
     * @param  array<mixed>  $content
     * @return array<string, string>
     */
    public static function photoIds(PageKey $key, array $content): array
    {
        $ids = [];
        foreach (self::expanded($key, $content) as $path => $box) {
            $id = $box->kind === Box::PHOTO ? data_get($content, $path.'.id') : null;
            if (is_string($id) && $id !== '') {
                $ids[$path] = $id;
            }
        }

        return $ids;
    }

    /**
     * $content with each photo's blank alt (where it has a photo) filled from the box its altFrom names, beside it.
     *
     * @param  array<string, Box>  $boxes  by path relative to $content
     * @param  array<mixed>  $content
     * @return array<mixed>
     */
    public static function withAltDefaults(array $boxes, array $content): array
    {
        foreach ($boxes as $path => $box) {
            if ($box->kind !== Box::PHOTO || $box->altFrom === null || data_get($content, $path.'.id') === null || data_get($content, $path.'.alt') !== '') {
                continue;
            }
            $source = data_get($content, self::sibling($path, $box->altFrom));
            $content = self::set($content, $path.'.alt', is_string($source) ? mb_substr(str_replace("\n", ' ', $source), 0, Box::MAX_ALT) : '');
        }

        return $content;
    }

    /**
     * $content with $value at the dotted $path, the arrays on the way made where missing (a typed data_set).
     *
     * @param  array<mixed>  $content
     * @return array<mixed>
     */
    public static function set(array $content, string $path, mixed $value): array
    {
        $parts = explode('.', $path, 2);
        $head = $parts[0];
        $content[$head] = isset($parts[1]) ? self::set(is_array($content[$head] ?? null) ? $content[$head] : [], $parts[1], $value) : $value;

        return $content;
    }

    /** The path of $name beside $path: in the same section or list item. */
    public static function sibling(string $path, string $name): string
    {
        $at = strrpos($path, '.');

        return $at === false ? $name : substr($path, 0, $at).'.'.$name;
    }

    /** The label of the box at $path on the staff form (a list's index left out). */
    public static function labelKey(string $path): string
    {
        return 'website.pages.box.'.implode('.', array_filter(explode('.', $path), fn (string $part): bool => ! ctype_digit($part)));
    }

    /** The heading of the section the box at $path is in. */
    public static function sectionKey(string $path): string
    {
        return 'website.pages.section.'.explode('.', $path)[0];
    }

    /** @return array<string, Box> */
    private static function head(): array
    {
        return ['head.eyebrow' => Box::line(80), 'head.title' => Box::line(120), 'head.sub' => Box::text(300)];
    }

    /** @return array<string, Box> the closing band; its button's target is fixed in the page's view */
    private static function closingBand(): array
    {
        return ['cta.line' => Box::line(160), 'cta.button' => Box::line(40)];
    }

    /** @return array<string, Box> */
    private static function seo(): array
    {
        return ['seo.title' => Box::line(70), 'seo.description' => Box::line(160)];
    }
}
