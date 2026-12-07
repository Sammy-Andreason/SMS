<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Contracts\SourceLink;

/**
 * The link from a journal to the document it was posted from (plan M1; manifest `sourceLinks`): the first answer of a
 * module that is on in the current school (SchoolModules::isOn), in module order; and only when the signed-in viewer
 * may open that page (RouteAccess: every `can:` permission of the named route it leads to; a route with none is
 * never linked). The route must be the answering module's own (its name starts with the module's key and a dot), and
 * the link always leads into the current school, whatever the target's parameters say (phase L review I6). Ledger
 * names no module: it renders this.
 */
final readonly class SourceLinks
{
    public function __construct(private ModuleList $modules, private SchoolModules $schoolModules, private RouteAccess $routes, private CurrentSchool $current) {}

    /**
     * The link of one source document; null when it has none.
     *
     * @return array{url: string, label: string}|null
     */
    public function for(string $sourceType, string $sourceId): ?array
    {
        return $this->forMany([[$sourceType, $sourceId]])[self::key($sourceType, $sourceId)] ?? null;
    }

    /**
     * The links of many source documents ($sources: [source type, source id] pairs) in one pass (phase F cleanup 3): each
     * module asked once for all of them, and whether the viewer may open a route worked out once per route. By
     * key(); a document with no link (none found, or one the viewer may not open) is left out.
     *
     * @param  list<array{string, string}>  $sources
     * @return array<string, array{url: string, label: string}>
     */
    public function forMany(array $sources): array
    {
        $left = [];
        foreach ($sources as [$type, $id]) {
            $left[$type][$id] = true;
        }
        $found = [];
        $mayOpen = [];
        foreach ($this->modules->all as $manifest) {
            if ($left === [] || $manifest->sourceLinks === [] || ! $this->schoolModules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->sourceLinks as $class) {
                $source = app($class);
                if (! $source instanceof SourceLink || $left === []) {
                    continue;
                }
                foreach ($source->links(array_map(fn (array $ids): array => array_map(strval(...), array_keys($ids)), $left)) as $type => $targets) {
                    foreach ($targets as $id => $target) {
                        $id = (string) $id;
                        if (! isset($left[$type][$id])) {
                            continue;
                        }
                        // The first module to answer has the document, whether or not the viewer may open its page.
                        unset($left[$type][$id]);
                        if ($mayOpen[$manifest->key.' '.$target->route] ??= $this->routes->mayOpenOf($manifest->key, $target->route)) {
                            $found[self::key($type, $id)] = ['url' => route($target->route, [...$target->parameters, 'school' => $this->current->require()]), 'label' => $target->label];
                        }
                    }
                    if (($left[$type] ?? null) === []) {
                        unset($left[$type]);
                    }
                }
            }
        }

        return $found;
    }

    /** The key forMany() gives the link of the document $sourceId of $sourceType. */
    public static function key(string $sourceType, string $sourceId): string
    {
        return $sourceType.' '.$sourceId;
    }
}
