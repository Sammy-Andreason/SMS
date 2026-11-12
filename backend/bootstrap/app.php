<?php

use App\Platform\Http\RenderProblems;
use App\Platform\Http\RequireAppVersion;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First in the group, so an outdated app is told to update before anything else answers.
        $middleware->api(prepend: [RequireAppVersion::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every error under /api is application/problem+json.
        RenderProblems::register($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
