<?php

declare(strict_types=1);

use App\Platform\Authorization\AccessContext;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Http\SetSignedSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Support\ActsInSchool;
use Tests\Support\Pdf;
use Tests\Support\RouteWalker;

/*
 * The app's file link (plan F2, P10): GET /api/v1/files/{tenant}/{file}, signed for a few minutes by
 * FileStore::appUrl(), opened with no token and no session. The signature is the only authority: it is minted only by
 * an endpoint that checked its own permission first.
 */

afterEach(function (): void {
    ActsInSchool::none();
});

/** A stored PDF of $school, made in its context. */
function appLinkPdfIn(School $school, string $body = 'receipt'): StoredFile
{
    return app(CurrentSchool::class)->run($school, fn (): StoredFile => app(FileStore::class)
        ->putGenerated(Pdf::bytes($body), 'fees', 'application/pdf', 'Receipt R-0001.pdf'));
}

/** The app link FileStore mints for $file, in $school's context. */
function appLink(School $school, StoredFile $file, int $minutes = 5): string
{
    return app(CurrentSchool::class)->run($school, fn (): string => app(FileStore::class)->appUrl($file, $minutes));
}

it('checks the signature first, then sets the school, then binds the file', function (): void {
    [$a] = twoSchools();
    $file = appLinkPdfIn($a);
    $route = RouteFacade::getRoutes()->match(Request::create(appLink($a, $file)));
    $order = [];
    foreach (app('router')->gatherRouteMiddleware($route) as $middleware) {
        $order[] = is_string($middleware) ? explode(':', $middleware)[0] : 'closure';
    }
    $position = fn (string $class): int => (int) array_search($class, $order, true);

    expect($route->getName())->toBe('platform.files.app')
        ->and($order)->toContain(ValidateSignature::class, SetSignedSchool::class, SubstituteBindings::class)
        ->and($position(ValidateSignature::class))->toBeLessThan($position(SetSignedSchool::class))
        ->and($position(SetSignedSchool::class))->toBeLessThan($position(SubstituteBindings::class))
        // No sign-in, no API school middleware, no permission: the signature is the authority.
        ->and(array_filter($route->gatherMiddleware(), fn (mixed $m): bool => is_string($m)
            && (str_starts_with($m, 'auth') || $m === 'school' || str_starts_with($m, 'can:'))))->toBe([]);
});

it('opens a stored PDF from its signed link with no token and no session, inline', function (): void {
    [$a] = twoSchools();
    $file = appLinkPdfIn($a);
    $url = appLink($a, $file);

    expect($url)->toContain("/api/v1/files/{$a->id}/{$file->id}")->toContain('signature=')->toContain('expires=');

    $response = http()->get($url);

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $response->headers->get('Content-Disposition'))->toStartWith('inline;')->toContain('Receipt R-0001.pdf')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($response->streamedContent())->toBe(Pdf::bytes('receipt'));
});

it('sends any type the browser is not to show as an attachment', function (): void {
    [$a] = twoSchools();
    $sheet = app(CurrentSchool::class)->run($a, fn (): StoredFile => app(FileStore::class)
        ->putGenerated('PK sheet', 'ledger', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Statement.xlsx'));

    $response = http()->get(appLink($a, $sheet));

    $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $response->headers->get('Content-Disposition'))->toStartWith('attachment;');
});

it('refuses the link once expired and when any part of it is changed', function (): void {
    [$a, $b] = twoSchools();
    $file = appLinkPdfIn($a);
    $other = appLinkPdfIn($a, 'other');
    $url = appLink($a, $file);

    $forbidden = function (string $url): void {
        http()->get($url)->assertForbidden()->assertJsonPath('code', ProblemCodes::SCHOOL_FORBIDDEN);
    };

    // Unsigned: refused before tenancy, so even an unknown school is a 403 and not a 404.
    $forbidden("/api/v1/files/{$a->id}/{$file->id}");
    $forbidden('/api/v1/files/0190a5f0-0000-7000-8000-000000000000/'.$file->id);
    // Each part changed: the school, the file (another real one, and one that does not exist), the expiry, the signature.
    $forbidden(str_replace($a->id, $b->id, $url));
    $forbidden(str_replace($file->id, $other->id, $url));
    $forbidden(str_replace($file->id, '0190a5f0-0000-7000-8000-000000000000', $url));
    $forbidden(str_replace('expires=', 'expires=9', $url));
    $forbidden((string) preg_replace('/signature=([0-9a-f])/', 'signature=0$1', $url));
    $forbidden($url.'&inline=0');

    http()->get($url)->assertOk();

    Carbon::setTestNow(now()->addMinutes(6));
    $forbidden($url);
});

it('answers 404 for a file of another school and for an unknown or inactive school', function (): void {
    [$a, $b] = twoSchools();
    $theirs = appLinkPdfIn($b);
    $notFound = function (string $tenant, string $file): void {
        http()->get(RouteWalker::signedUrlFor('platform.files.app', ['tenant' => $tenant, 'file' => $file]))
            ->assertNotFound()->assertJsonPath('code', ProblemCodes::RESOURCE_NOT_FOUND);
    };

    // Correctly signed, but B's file under A: the file binds within A, so it is not found, as a missing one is not.
    $notFound($a->id, $theirs->id);
    $notFound($a->id, '0190a5f0-0000-7000-8000-000000000000');
    // No such school, and not a uuid at all.
    $notFound('0190a5f0-0000-7000-8000-000000000000', $theirs->id);
    $notFound('hillview', $theirs->id);

    // B's own link opens; once B is inactive the same link is a 404.
    $link = appLink($b, $theirs);
    http()->get($link)->assertOk();
    $b->forceFill(['is_active' => false])->save();
    http()->get($link)->assertNotFound()->assertJsonPath('code', ProblemCodes::RESOURCE_NOT_FOUND);
});

it('leaves no school current after the request', function (): void {
    [$a] = twoSchools();
    $file = appLinkPdfIn($a);

    http()->get(appLink($a, $file))->assertOk();

    expect(app(CurrentSchool::class)->get())->toBeNull()
        ->and(app()->bound(AccessContext::class))->toBeFalse();
});

it('sets the school with no access and forgets the tenant parameter before the file binds', function (): void {
    [$a] = twoSchools();
    $route = RouteFacade::getRoutes()->match(Request::create("/api/v1/files/{$a->id}/0190a5f0-0000-7000-8000-000000000000"));
    $request = Request::create("/api/v1/files/{$a->id}/0190a5f0-0000-7000-8000-000000000000");
    $request->setRouteResolver(fn () => $route);
    $route->bind($request);
    $seen = [];

    app(SetSignedSchool::class)->handle($request, function () use (&$seen, $route) {
        $seen = [
            'school' => app(CurrentSchool::class)->id(),
            'access' => app()->bound(AccessContext::class),
            'parameters' => array_keys($route->parameters()),
        ];

        return response('ok');
    });

    expect($seen)->toBe(['school' => $a->id, 'access' => false, 'parameters' => ['file']]);

    app()->terminate();
    expect(app(CurrentSchool::class)->get())->toBeNull();
});

it('refuses to mint a link for another school\'s file', function (): void {
    [$a, $b] = twoSchools();
    $theirs = appLinkPdfIn($b);

    expect(fn () => appLink($a, $theirs))->toThrow(LogicException::class);
});

it('keeps the route out of the published API description', function (): void {
    $spec = (string) file_get_contents(base_path('../docs/api/openapi-v1.json'));

    expect(RouteFacade::has('platform.files.app'))->toBeTrue()
        ->and($spec)->not->toContain('/v1/files/');
});
