<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Contracts\SourceLink;
use Illuminate\Routing\Router;

/**
 * The link from a journal to the document it was posted from (plan M1; manifest `sourceLinks`): the first answer of a
 * module that is on in the current school (SchoolModules::isOn), in module order; and only when the signed-in viewer
 * may open that page, that is holds every `can:` permission of the named route it leads to. Ledger names no module:
 * it renders this.
 */
final readonly class SourceLinks
{
    public function __construct(private ModuleList $modules, private SchoolModules $schoolModules, private Router $router, private CurrentSchool $current) {}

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
                    return $this->mayOpen($target->route)
                        ? ['url' => route($target->route, ['school' => $this->current->require(), ...$target->parameters]), 'label' => $target->label]
                        : null;
                }
            }
        }

        return null;
    }

    /** Whether the current access holds every `can:` permission of the route named $name (none: no such route). */
    private function mayOpen(string $name): bool
    {
        $route = $this->router->getRoutes()->getByName($name);
        $access = AccessContext::current();
        if ($route === null || $access === null) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:') && ! $access->can(substr($middleware, 4))) {
                return false;
            }
        }

        return true;
    }
}
