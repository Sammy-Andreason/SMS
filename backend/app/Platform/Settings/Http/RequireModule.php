<?php

declare(strict_types=1);

namespace App\Platform\Settings\Http;

use App\Platform\Settings\SchoolModules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `module:<key>` (alias in bootstrap/app.php): a route of a switchable module answers 404 while the module is off in
 * the current school, as if the page did not exist. Runs after the tenant middleware, and is Livewire persistent
 * middleware (AppServiceProvider), so an open page's next update is refused once the module is switched off. An
 * unknown key throws (SchoolModules::isOn): a typo must not leave a route open.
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
