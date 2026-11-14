<?php

declare(strict_types=1);

namespace App\Platform\Settings\Http;

use App\Platform\Settings\SchoolModules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `module:<key>`: a route of a module switched off in the current school answers 404. Livewire persistent
 * middleware too (AppServiceProvider), so an open page's next update is refused once the module is off.
 */
final readonly class RequireModule
{
    public function __construct(private SchoolModules $modules) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $module): Response
    {
        abort_unless($this->modules->isOn($module), 404);

        return $next($request);
    }
}
