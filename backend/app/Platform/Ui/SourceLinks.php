<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\Contracts\SourceLink;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The link from a journal to the document it was posted from (plan M1; manifest `sourceLinks`): the first answer of a
 * module that is on in the current school (SchoolModules::isOn) and whose SourceLink gives a url and a label, in
 * module order; and only when the signed-in viewer may open that page, that is holds every `can:` permission of the
 * route it leads to. Ledger names no module: it renders this.
 */
final readonly class SourceLinks
{
    public function __construct(private ModuleList $modules, private SchoolModules $schoolModules, private Router $router) {}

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
                $link = app($class);
                if (! $link instanceof SourceLink) {
                    continue;
                }
                $url = $link->url($sourceType, $sourceId);
                $label = $url === null ? null : $link->label($sourceType);
                if ($url !== null && $label !== null) {
                    return $this->mayOpen($url) ? ['url' => $url, 'label' => $label] : null;
                }
            }
        }

        return null;
    }

    /** Whether the current access holds every `can:` permission of the route $url leads to (none: no route here). */
    private function mayOpen(string $url): bool
    {
        try {
            $route = $this->router->getRoutes()->match(Request::create($url));
        } catch (HttpException) {
            return false;
        }

        $access = AccessContext::current();
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:') && ! ($access?->can(substr($middleware, 4)) ?? false)) {
                return false;
            }
        }

        return $access !== null;
    }
}
