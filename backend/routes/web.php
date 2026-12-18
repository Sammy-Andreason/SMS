<?php

use App\Platform\Authorization\Http\SetSchoolTenant;
use App\Platform\Http\DryRunCheck;
use App\Platform\Http\StaffRobots;
use App\Platform\Identity\Http\WebLogoutController;
use App\Platform\Identity\Livewire\NotLinked;
use App\Platform\Identity\Livewire\OtpLogin;
use App\Platform\Identity\Livewire\SchoolChooser;
use App\Platform\Identity\LocalSignIn;
use App\Platform\Modules\ModuleList;
use App\Platform\Tenancy\PublicHosts;
use App\Platform\Ui\Livewire\SchoolHome;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Loaded under the `web` middleware group (session, CSRF, flashed errors and old input).

// The schools' public websites (website plan N3), first: each module's Routes/public.php, twice. On a school's own
// domain (any host but a staff host, PublicHosts) the host group answers every path, ending in its not-found page, so
// nothing below is reachable there. On a staff host, the same pages answer under /site/{site}. school.public sets the
// school; `module:<key>` answers the site's 404 while the module is off. The host group comes first, so /site/{x} on a
// school's domain is that school's not-found page, never another school's site.
foreach (app(ModuleList::class)->routeFiles('public.php') as $module => $file) {
    Route::domain('{websiteHost}')->where(['websiteHost' => PublicHosts::pattern()])
        ->middleware(['school.public', "module:{$module}"])->name('site.host.')->group($file);
    Route::prefix('site/{site}')->middleware(['school.public', "module:{$module}"])->name('site.slug.')->group($file);
}

// The staff web (ARCHITECTURE 1.6), on the staff hosts.

Route::redirect('/', '/schools');

// The staff host's robots.txt (website plan N30): nothing here is for search engines, the schools' sites under
// /site/{slug} included (a school's own domain answers its own robots.txt). public/robots.txt is gone, since the web
// server would serve it before PHP on every host.
Route::get('/robots.txt', StaffRobots::class)->name('robots');

// The pilot dry run's check (C16): which database the served app is on, in that environment only.
if (app()->environment(DryRunCheck::ENVIRONMENT)) {
    Route::get('/dryrun', DryRunCheck::class)->name('dryrun.check');
}

// Local development only: the one-time sign-in link of `dev:sign-in-link`, for browser tests (LocalSignIn).
if (app()->environment('local')) {
    Route::group([], LocalSignIn::ROUTES);
}

Route::middleware('guest')->group(function (): void {
    Route::livewire('/login', OtpLogin::class)->name('login');
    // A school's own sign-in page. The parameter is not `{school}`: this page is public, and every route with a
    // `school` parameter is a tenant route that the guard rails require to run school.web and a permission.
    Route::livewire('/s/{schoolSlug}/login', OtpLogin::class)->name('school.login');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', WebLogoutController::class)->name('logout');
    Route::livewire('/schools', SchoolChooser::class)->name('schools');
    Route::livewire('/not-linked', NotLinked::class)->name('not-linked');
});

// One school's screens. school.web (SetSchoolTenant) sets the school and the user's access on every request,
// Livewire updates included; every route here declares its permission with `can:`.
Route::middleware(['auth', 'school.web'])->prefix('s/{school:slug}')->group(function (): void {
    Route::livewire('/', SchoolHome::class)->middleware('can:school.structure.view')->name('school.home');
    // Support access (the school admin grants the platform owner time-limited support).
    Route::group([], app_path('Platform/Support/Routes/web.php'));
    // The school's settings and module switches.
    Route::group([], app_path('Platform/Settings/Routes/web.php'));
    // The approvals inbox: every module's documents waiting for this user's decision (plan M5).
    Route::group([], app_path('Platform/Approvals/Routes/web.php'));
    // Stored files, downloaded through a signed link.
    Route::group([], app_path('Platform/Files/Routes/web.php'));

    // Each module's web screens (app/Modules/<Module>/Routes/web.php), in module order, each tagged with its module
    // so the route walker can require `module:<key>` on a switchable module's routes.
    foreach (app(ModuleList::class)->routeFiles('web.php') as $module => $file) {
        Route::metadata(['module' => $module])->group($file);
    }
});

// The owner area (ARCHITECTURE 1.6, 2.4): the platform owner's own group, with no tenancy. `owner`
// (EnsurePlatformOwner) refuses anyone else on every request, Livewire updates included; no school is ever current
// here. Nothing in it reads a school's data: counts come from owner_usage_counts, and a school opens only under a
// support grant, as support, through the school routes above.
Route::middleware(['auth', 'owner'])->prefix('owner')->group(app_path('Platform/Owner/Routes/web.php'));

// A URL no route answers. Without a route the web group (session, so who is signed in) never runs, and the 404 page
// could not tell a signed-in user from a guest (browser test N3). Under /s/{slug}/ the school is resolved the way the
// staff web does it, so the page names it for someone who is staff in it; anyone else (another school's slug, one that
// does not exist, a guest) gets the same plain 404, which says nothing of whether the school exists.
Route::fallback(function (Request $request): never {
    $segments = $request->segments();

    if (count($segments) >= 2 && $segments[0] === 's' && $request->user() !== null) {
        $request->route()?->setParameter('school', $segments[1]);

        try {
            app(SetSchoolTenant::class)->handle($request, fn (): never => throw new NotFoundHttpException);
        } catch (AccessDeniedHttpException|AuthenticationException) {
            // Not staff in that school, or no such school: the plain 404 below.
        }
    }

    throw new NotFoundHttpException;
});
