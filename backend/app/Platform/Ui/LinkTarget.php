<?php

declare(strict_types=1);

namespace App\Platform\Ui;

/**
 * A page a module offers as a link (SourceLink): its route's name, the route's parameters other than the school
 * (SourceLinks adds the current one), and the link's words.
 */
final readonly class LinkTarget
{
    /** @param  array<string, string>  $parameters */
    public function __construct(
        public string $route,
        public array $parameters,
        public string $label,
    ) {}
}
