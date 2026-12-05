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
     * @return array{url: string, label: string}|null
     */
    public function for(string $sourceType, string $sourceId): ?array
    {
        foreach ($this->modules->all as $manifest) {
            if ($manifest->sourceLinks === [] || ! $this->schoolModules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->sourceLinks as $class) {
                $source = app($class);
                $target = $source instanceof SourceLink ? $source->link($sourceType, $sourceId) : null;
                if ($target !== null) {
                    return str_starts_with($target->route, $manifest->key.'.') && $this->routes->mayOpen($target->route)
                        ? ['url' => route($target->route, [...$target->parameters, 'school' => $this->current->require()]), 'label' => $target->label]
                        : null;
                }
            }
        }

        return null;
    }
}
