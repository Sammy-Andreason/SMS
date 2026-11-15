<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Modules\ModuleList;
use App\Platform\Reporting\Contracts\Report;
use LogicException;

/**
 * Every module's reports (the manifests' `reports`), by key. A report's key must start with its module's key and be
 * unique. A singleton built from the ModuleList (a test rebinds it with fixture manifests added).
 */
final class ReportRegistry
{
    /** @var array<string, class-string<Report>>|null key => class, built on first use */
    private ?array $classes = null;

    public function __construct(private readonly ModuleList $modules) {}

    /** @throws LogicException for a key no module registered */
    public function get(string $key): Report
    {
        return self::make($this->classes()[$key] ?? throw new LogicException("No module registers the report [{$key}]."));
    }

    public function has(string $key): bool
    {
        return isset($this->classes()[$key]);
    }

    /** @return array<string, class-string<Report>> */
    private function classes(): array
    {
        if ($this->classes !== null) {
            return $this->classes;
        }

        $classes = [];
        foreach ($this->modules->all as $manifest) {
            foreach ($manifest->reports as $class) {
                $key = self::make($class)->key();
                if (! str_starts_with($key, $manifest->key.'.')) {
                    throw new LogicException("Report [{$key}] of module [{$manifest->key}] must be keyed \"{$manifest->key}.<name>\".");
                }
                if (isset($classes[$key])) {
                    throw new LogicException("Two reports are keyed [{$key}].");
                }
                $classes[$key] = $class;
            }
        }

        return $this->classes = $classes;
    }

    /** @param  class-string<Report>  $class */
    private static function make(string $class): Report
    {
        $report = app($class);

        return $report instanceof Report ? $report : throw new LogicException("[{$class}] did not resolve to a report.");
    }
}
