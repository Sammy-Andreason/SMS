<?php

declare(strict_types=1);

namespace App\Platform\Http\OpenApi;

use App\Platform\Http\Console\ExportOpenApiCommand;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Server;
use Illuminate\Support\ServiceProvider;

/**
 * The generated API description (ARCHITECTURE 7, plan S15 and S16): Scramble, a dev dependency, so nothing here runs
 * where it is not installed. No docs route in any environment; the description is the committed
 * docs/api/openapi-v1.json, written by `php artisan api:openapi` and checked by OpenApiSpecTest.
 */
final class OpenApiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! class_exists(Scramble::class)) {
            return;
        }

        if ($this->app->runningInConsole()) {
            $this->commands([ExportOpenApiCommand::class]);
        }

        Scramble::configure()
            ->expose(false)
            ->useConfig([
                ...(array) config('scramble'),
                'security_strategy' => [MiddlewareAuthSecurityStrategy::class, [
                    'middleware' => ['auth:sanctum'],
                    'scheme' => SecurityScheme::http('bearer'),
                ]],
            ])
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                // A literal relative server, so the file is the same on every machine (Scramble passes it through url()).
                $openApi->servers = [new Server('/api')];
            });
    }
}
