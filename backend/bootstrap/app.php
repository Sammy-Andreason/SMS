<?php

use App\Platform\Audit\AssignRequestContext;
use App\Platform\Authorization\Http\ResolveSchool;
use App\Platform\Authorization\Http\SetSchoolTenant;
use App\Platform\Http\Idempotency\Idempotent;
use App\Platform\Http\RenderProblems;
use App\Platform\Http\RequireAppVersion;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Settings\Http\RequireModule;
use App\Platform\Tenancy\Http\SetPublicSchool;
use App\Platform\Tenancy\Http\SetSignedSchool;
use App\Platform\Ui\UnroutedNotFound;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ValidateSignature;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
        // The staff web's (school.web, for /s/{school:slug}/...) goes in the same place for the same reason. It is
        // also Livewire persistent middleware (AppServiceProvider), so updates re-run it. (One alias() call: each
        // call replaces the aliases set before it.) `owner` guards the owner area (/owner), which has no school.
        // `module:<key>` answers 404 for a route of a module switched off in the current school, so it runs after
        // the tenant middleware (route middleware follows the group's). `school.public` (SetPublicSchool) sets the
        // school of a public website request from its host or /site/{site}, for anonymous visitors; it too runs before
        // route model binding. `school.signed` (SetSignedSchool) sets the school of a signed app link (plan F2) from
        // its `tenant` parameter, with no user; it too runs before route model binding. `idempotent` (Idempotent) wants an Idempotency-Key on a state-changing API POST; it runs
        // after the route's `can:`, so a refused role never reads or stores a key.
        $middleware->alias([
            'school' => ResolveSchool::class,
            'school.web' => SetSchoolTenant::class,
            'school.public' => SetPublicSchool::class,
            'school.signed' => SetSignedSchool::class,
            'owner' => EnsurePlatformOwner::class,
            'module' => RequireModule::class,
            'idempotent' => Idempotent::class,
        ]);
        $middleware->appendToPriorityList(Authorize::class, Idempotent::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveSchool::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, SetSchoolTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, SetPublicSchool::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, SetSignedSchool::class);
        // A signed app link is checked before its school is set: an unsigned or altered one never reaches tenancy.
        $middleware->prependToPriorityList(SetSignedSchool::class, ValidateSignature::class);

        // A signed-in user on /login goes to their schools; a guest on a staff page goes to /login.
        $middleware->redirectUsersTo('/schools');
        $middleware->redirectGuestsTo('/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every error under /api is application/problem+json.
        RenderProblems::register($exceptions);

        // Secrets are never flashed back into the session with a failed form: login codes and CIDs.
        $exceptions->dontFlash(['code', 'cid', 'otp']);

        // A URL no route answers never ran the web group: start the session so the 404 knows who is signed in (N3).
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => $request->hasSession() || $request->is('api/*') || $request->expectsJson()
            ? null
            : app(UnroutedNotFound::class)->render($request));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
