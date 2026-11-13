<?php

use App\Platform\Audit\AssignRequestContext;
use App\Platform\Authorization\Http\ResolveSchool;
use App\Platform\Http\RenderProblems;
use App\Platform\Http\RequireAppVersion;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Every request gets a request id and an api/web channel for the audit log.
        $middleware->append(AssignRequestContext::class);

        // First in the group, so an outdated app is told to update before anything else answers.
        $middleware->api(prepend: [RequireAppVersion::class]);

        // The school API middleware. It must run after authentication and before route model binding, so model
        // parameters bind with the school (and its RLS setting) already in place: another school's id is a 404.
        $middleware->alias(['school' => ResolveSchool::class]);
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveSchool::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every error under /api is application/problem+json.
        RenderProblems::register($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
