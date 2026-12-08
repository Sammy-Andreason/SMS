<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use Illuminate\Contracts\Container\Container;

/**
 * The services tagged for a Ledger contract (the close checks, the cash counts) whose module is on in the current
 * school; a module that is off is not asked at all. A service's module is the module whose directory its class lives in
 * (`App\Modules\Fees\...` is the module in `app/Modules/Fees`); a class outside every module is always asked.
 */
final readonly class TaggedOnModules
{
    public function __construct(private Container $container, private ModuleList $modules, private SchoolModules $on) {}

    /**
     * The services tagged $tag that implement $type, of modules that are on, in the order they were tagged.
     *
     * @template T of object
     *
     * @param  class-string<T>  $type
     * @return list<T>
     */
    public function of(string $tag, string $type): array
    {
        $services = [];
        foreach ($this->container->tagged($tag) as $service) {
            if (! $service instanceof $type) {
                continue;
            }
            $module = $this->moduleOf($service);
            if ($module === null || $this->on->isOn($module)) {
                $services[] = $service;
            }
        }

        return $services;
    }

    /** The key of the module $service belongs to, or null for a class outside every module. */
    private function moduleOf(object $service): ?string
    {
        $parts = explode('\\', $service::class);
        if (count($parts) < 3 || $parts[0] !== 'App' || $parts[1] !== 'Modules') {
            return null;
        }

        foreach ($this->modules->all as $manifest) {
            if (basename($manifest->path) === $parts[2]) {
                return $manifest->key;
            }
        }

        return null;
    }
}
