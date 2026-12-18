<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds the routes that belong to one school: API `/api/v1/schools/{school}/...` and
 * web `/s/{school:slug}/...`. Both have a `school` parameter.
 */
final class RouteWalker
{
    /** Middleware that sets the school and resolves access: the API's ResolveSchool and the web's SetSchoolTenant. */
    public const array TENANT_MIDDLEWARE = ['school', 'school.web'];

    /**
     * @return list<Route>
     */
    public static function schoolRoutes(): array
    {
        $routes = [];

        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (in_array('school', $route->parameterNames(), true)) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    /**
     * Routes under the web school prefix `s/` that the school checks cannot see, as URIs: no `school` parameter,
     * and not the one public page there (the route named school.login at `s/{schoolSlug}/login`, which uses
     * `{schoolSlug}` on purpose). The exemption takes the name and the URI together, so another route given that
     * name is still reported (N3).
     *
     * @return list<string>
     */
    public static function webRoutesOutsideTheSchoolChecks(): array
    {
        $strays = [];

        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (self::isWeb($route) && ! in_array('school', $route->parameterNames(), true) && ! self::isPublicSchoolLogin($route)) {
                $strays[] = $route->uri();
            }
        }

        sort($strays);

        return $strays;
    }

    /** The owner area's middleware (EnsurePlatformOwner), and its prefix. */
    public const string OWNER_MIDDLEWARE = 'owner';

    public const string OWNER_PREFIX = 'owner';

    /**
     * What is wrong with the owner area's routes, as messages: every route under `owner/` (and `owner` itself) must
     * run `auth` and `owner`, and no tenant middleware nor a `school` parameter (the owner area has no school); and
     * a route running `owner` must be under that prefix (an owner screen elsewhere would dodge this check).
     *
     * @return list<string>
     */
    public static function ownerRouteProblems(): array
    {
        $problems = [];

        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            $middleware = array_filter($route->gatherMiddleware(), is_string(...));
            $underPrefix = self::isOwner($route);
            $runsOwner = in_array(self::OWNER_MIDDLEWARE, $middleware, true);

            if ($runsOwner && ! $underPrefix) {
                $problems[] = "/{$route->uri()} runs owner outside /".self::OWNER_PREFIX;
            }

            if (! $underPrefix) {
                continue;
            }

            if (! in_array('auth', $middleware, true) || ! $runsOwner) {
                $problems[] = "/{$route->uri()} does not run auth and owner";
            }

            if (in_array('school', $route->parameterNames(), true) || self::runsTenantMiddleware($route)) {
                $problems[] = "/{$route->uri()} is an owner route with a school";
            }
        }

        sort($problems);

        return $problems;
    }

    /** A route of the owner area: `owner` or under `owner/`. */
    public static function isOwner(Route $route): bool
    {
        return $route->uri() === self::OWNER_PREFIX || str_starts_with($route->uri(), self::OWNER_PREFIX.'/');
    }

    /** The one public page under `s/`: the school's own sign-in page, by its name and its URI both. */
    private static function isPublicSchoolLogin(Route $route): bool
    {
        return $route->getName() === 'school.login' && $route->uri() === 's/{schoolSlug}/login';
    }

    /**
     * The school routes the dynamic suites probe: those passing the static checks (a `can:` permission and a
     * tenant middleware). The rest are reported by the static checks, so nothing is silently skipped.
     *
     * @return list<Route>
     */
    public static function probeableRoutes(): array
    {
        return array_values(array_filter(
            self::schoolRoutes(),
            fn (Route $route): bool => self::declaresPermission($route) && self::runsTenantMiddleware($route),
        ));
    }

    /**
     * What is wrong with the switchable modules' routes, as messages: every school route a switchable module
     * registers (route metadata `module`, set where routes/web.php and routes/api.php load each module's file) runs
     * `module:<its key>`, except the manifest's `switch.startRoute`, the page that switches the module on.
     *
     * @param  list<ModuleManifest>  $manifests
     * @return list<string>
     */
    public static function moduleMiddlewareProblems(array $manifests): array
    {
        $switchable = [];
        foreach ($manifests as $manifest) {
            if ($manifest->isSwitchable()) {
                $switchable[$manifest->key] = $manifest->switch?->startRoute;
            }
        }

        $problems = [];
        foreach (self::schoolRoutes() as $route) {
            $module = $route->getMetadata('module');

            if (! is_string($module) || ! array_key_exists($module, $switchable)) {
                continue;
            }

            $runsModule = in_array("module:{$module}", $route->gatherMiddleware(), true);
            if (! $runsModule && $route->getName() !== $switchable[$module]) {
                $problems[] = "/{$route->uri()} is a route of the switchable module [{$module}] without `module:{$module}`";
            }
        }

        sort($problems);

        return $problems;
    }

    /**
     * Routes that run a `module:` middleware before their `can:` one, as messages: the permission answers first
     * (403), so whether a module is on is never told to someone who may not open the page anyway.
     *
     * @return list<string>
     */
    public static function moduleBeforePermissionProblems(): array
    {
        $problems = [];
        foreach (self::schoolRoutes() as $route) {
            $middleware = array_values(array_filter($route->gatherMiddleware(), is_string(...)));
            $module = self::firstIndex($middleware, 'module:');

            if ($module === null) {
                continue;
            }

            $can = self::firstIndex($middleware, 'can:');
            if ($can === null || $can > $module) {
                $problems[] = "/{$route->uri()} runs {$middleware[$module]} before its `can:`";
            }
        }

        sort($problems);

        return $problems;
    }

    /**
     * Switches every switchable module on in $school (as a starting state, past SwitchModule's rules), so the
     * dynamic walks reach a module's routes instead of its 404. Call outside any school and transaction.
     */
    public static function switchModulesOn(School $school): void
    {
        app(CurrentSchool::class)->run($school, function (): void {
            foreach (app(ModuleList::class)->switchable() as $manifest) {
                SchoolModule::query()->updateOrCreate(['module_key' => $manifest->key], ['enabled_at' => now()]);
            }
        });
    }

    /**
     * @param  list<string>  $middleware
     */
    private static function firstIndex(array $middleware, string $prefix): ?int
    {
        foreach ($middleware as $index => $name) {
            if (str_starts_with($name, $prefix)) {
                return $index;
            }
        }

        return null;
    }

    /** Whether the route declares a permission through a `can:` middleware. */
    public static function declaresPermission(Route $route): bool
    {
        return self::permissionOf($route) !== null;
    }

    /** The ability of the route's `can:` middleware (without any model arguments), if it has one. */
    public static function permissionOf(Route $route): ?string
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:') && strlen($middleware) > 4) {
                return explode(',', substr($middleware, 4))[0];
            }
        }

        return null;
    }

    /**
     * Every permission the route's `can:` middleware names, in order: a route needing two (the staff bank account and
     * documents forms) lets in only a holder of both.
     *
     * @return list<string>
     */
    public static function permissionsOf(Route $route): array
    {
        $permissions = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:') && strlen($middleware) > 4) {
                $permissions[] = explode(',', substr($middleware, 4))[0];
            }
        }

        return $permissions;
    }

    public static function runsTenantMiddleware(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && in_array($middleware, self::TENANT_MIDDLEWARE, true)) {
                return true;
            }
        }

        return false;
    }

    /** A web screen (`/s/{school:slug}/...`, session auth) rather than an API route (token auth, problem bodies). */
    public static function isWeb(Route $route): bool
    {
        return str_starts_with($route->uri(), 's/');
    }

    /**
     * Calls the route as $user the way its clients do: a web screen with a session, an API route with a token
     * and a JSON request.
     *
     * @return TestResponse<Response>
     */
    public static function callAs(User $user, Route $route, string $path): TestResponse
    {
        self::addressToCaller($user, $route, $path);
        self::linkChildToCaller($user, $route, $path);
        self::ownLeaveRequestToCaller($user, $route, $path);
        self::payForPathChild($route, $path);
        $path = self::entitleReportCaller($user, $route, $path);

        if (self::isWeb($route)) {
            http()->actingAs($user, 'web');

            return http()->call(self::method($route), $path);
        }

        Sanctum::actingAs($user);

        return http()->json(self::method($route), $path);
    }

    /**
     * Records addressed to one person, which only that person may reach (an inbox notice is a 404 to anyone else,
     * the school's admin included). The walkers make them by factory, addressed to nobody in particular.
     */
    public const array ADDRESSED_MODELS = [InboxNotification::class];

    /**
     * Before a call, readdresses each addressed record named in $path (ADDRESSED_MODELS) to $user's own record in the
     * path's school, in whichever school the record lives. The positive control then reaches its own school's record,
     * and another school's record under the path's prefix differs from it only by the school, so its 404 can come
     * from tenancy alone, not from being someone else's notice. A caller bound to no record there (another school's
     * user) leaves the records as they are.
     */
    private static function addressToCaller(User $user, Route $route, string $path): void
    {
        $addressed = array_filter(self::modelParameters($route), fn (string $class): bool => in_array($class, self::ADDRESSED_MODELS, true));
        if ($addressed === []) {
            return;
        }

        $values = self::pathValues($route, $path);
        $key = $values['school'] ?? '';
        $school = School::query()->where(Str::isUuid($key) ? 'id' : 'slug', $key)->first();
        if ($school === null) {
            return;
        }

        $access = app(CurrentSchool::class)->run($school, fn () => app(SchoolAccess::class)->resolve($user, $school));
        $recipient = match (true) {
            $access->staffId !== null => [SubjectKind::Staff, $access->staffId],
            $access->guardianIds !== [] => [SubjectKind::Guardian, $access->guardianIds[0]],
            $access->studentId !== null => [SubjectKind::Student, $access->studentId],
            default => null,
        };
        if ($recipient === null) {
            return;
        }

        $ids = array_values(array_filter(array_map(fn (string $name): string => $values[$name] ?? '', array_keys($addressed)), Str::isUuid(...)));
        foreach (School::query()->get() as $each) {
            app(CurrentSchool::class)->run($each, fn () => InboxNotification::query()->whereKey($ids)
                ->update(['recipient_kind' => $recipient[0], 'recipient_id' => $recipient[1]]));
        }
    }

    /**
     * Before a call, makes each student named in $path (a parent's route, `children/{student}/...`) a current child of
     * $user's guardian record in the path's school, when $user is a parent there and the student lives in that
     * school. A parent reaches only their own child (any other is a 404, as ChildGuardians answers), so the positive
     * control needs the child to be the caller's; a student of another school is left alone, so its 404 under the
     * path's prefix still comes from tenancy alone. Staff callers and other routes are untouched (B5, S196).
     */
    private static function linkChildToCaller(User $user, Route $route, string $path): void
    {
        $children = array_keys(array_filter(self::modelParameters($route), fn (string $class): bool => $class === Student::class));
        if ($children === []) {
            return;
        }

        $values = self::pathValues($route, $path);
        $key = $values['school'] ?? '';
        $school = School::query()->where(Str::isUuid($key) ? 'id' : 'slug', $key)->first();
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, function () use ($user, $school, $children, $values): void {
            $guardianIds = app(SchoolAccess::class)->resolve($user, $school)->guardianIds;
            if ($guardianIds === []) {
                return;
            }

            foreach ($children as $name) {
                $studentId = $values[$name] ?? '';
                $linked = GuardianStudent::query()->current()->where('guardian_id', $guardianIds[0])->where('student_id', $studentId)->exists();
                if (Str::isUuid($studentId) && ! $linked && Student::query()->whereKey($studentId)->exists()) {
                    GuardianStudent::factory()->create(['guardian_id' => $guardianIds[0], 'student_id' => $studentId]);
                }
            }
        });
    }

    /**
     * Before a call, makes each leave request named in $path (a staff member's own leave, `leave/requests/{request}`,
     * Leave L4) the caller's own, when $user has a staff record in the path's school and the request lives there: a
     * staff member reaches only their own request (any other is a 404, as MyLeaveController answers), so the positive
     * control needs it to be theirs. It is made cancelled too, so two of the caller's requests never meet the
     * no-overlap constraint. A request of another school is left alone, so its 404 still comes from tenancy alone.
     */
    private static function ownLeaveRequestToCaller(User $user, Route $route, string $path): void
    {
        $requests = array_keys(array_filter(self::modelParameters($route), fn (string $class): bool => $class === LeaveRequest::class));
        if ($requests === []) {
            return;
        }

        $values = self::pathValues($route, $path);
        $key = $values['school'] ?? '';
        $school = School::query()->where(Str::isUuid($key) ? 'id' : 'slug', $key)->first();
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, function () use ($user, $school, $requests, $values): void {
            $staffId = app(SchoolAccess::class)->resolve($user, $school)->staffId;
            if ($staffId === null) {
                return;
            }

            foreach ($requests as $name) {
                $request = LeaveRequest::query()->find(Str::isUuid($values[$name] ?? '') ? $values[$name] : null);
                $request?->forceFill(['staff_id' => $staffId, 'status' => LeaveRequestStatus::Cancelled, 'cancelled_at' => now()])->save();
            }
        });
    }

    /**
     * Before a call to a parent's payment route (`children/{student}/.../{payment}`, F3), gives the path's payment a
     * line for the path's student when both live in the path's school: a payment that is not the child's is a 404
     * under that child (ChildFeesController), so the positive control needs the payment to be the child's. The
     * factory's payment has no lines; the one added carries its whole amount. A record of another school is left
     * alone, so its 404 under the path's prefix still comes from tenancy alone.
     */
    private static function payForPathChild(Route $route, string $path): void
    {
        $models = self::modelParameters($route);
        $student = array_search(Student::class, $models, true);
        $payment = array_search(FeePayment::class, $models, true);
        if (! is_string($student) || ! is_string($payment)) {
            return;
        }

        $values = self::pathValues($route, $path);
        $key = $values['school'] ?? '';
        $school = School::query()->where(Str::isUuid($key) ? 'id' : 'slug', $key)->first();
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, function () use ($values, $student, $payment): void {
            $paid = FeePayment::query()->find($values[$payment] ?? '');
            $child = $values[$student] ?? '';
            if ($paid !== null && Str::isUuid($child) && Student::query()->whereKey($child)->exists()
                && ! FeePaymentLine::query()->where('fee_payment_id', $paid->id)->where('student_id', $child)->exists()) {
                FeePaymentLine::factory()->create(['fee_payment_id' => $paid->id, 'student_id' => $child, 'amount' => $paid->amount]);
            }
        });
    }

    /**
     * Before a call to an attendance report (`attendance/reports/...`, B6, S204), makes the path's records ones the
     * caller may see, as linkChildToCaller does for a parent's child: whom a report shows is the report's own rule
     * (Attendance\Queries\ReportAccess), and any other record is a 404. A staff caller without `view_all` becomes the
     * class facilitator of the path's section, and the path's student is placed in a section they are class
     * facilitator of; a student caller (no guardian or staff record there) reads their own record, the path's student
     * replaced by theirs. Only records of the path's school are touched, so another school's record under the path's
     * prefix is still a 404 from tenancy alone. Returns the path to call.
     */
    private static function entitleReportCaller(User $user, Route $route, string $path): string
    {
        $models = self::modelParameters($route);
        if (! str_contains($route->uri(), 'attendance/reports/') || $models === []) {
            return $path;
        }

        $values = self::pathValues($route, $path);
        $key = $values['school'] ?? '';
        $school = School::query()->where(Str::isUuid($key) ? 'id' : 'slug', $key)->first();
        if ($school === null) {
            return $path;
        }

        return app(CurrentSchool::class)->run($school, function () use ($user, $school, $models, $values, $path): string {
            $access = app(SchoolAccess::class)->resolve($user, $school);
            $staff = $access->staffId !== null && ! $access->can('attendance.reports.view_all') ? $access->staffId : null;

            foreach ($models as $name => $class) {
                $id = $values[$name] ?? '';
                if ($class === Section::class && $staff !== null) {
                    Section::query()->find($id)?->forceFill(['class_facilitator_staff_id' => $staff])->save();
                } elseif ($class === Student::class && $staff !== null && Student::query()->whereKey($id)->exists()) {
                    $section = Section::factory()->create(['class_facilitator_staff_id' => $staff]);
                    $enrolment = Enrolment::factory()->create(['student_id' => $id, 'academic_year_id' => $section->academic_year_id, 'class_id' => $section->class_id]);
                    EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $section->id, 'starts_on' => $enrolment->joined_on]);
                } elseif ($class === Student::class && $access->studentId !== null && $access->staffId === null && $access->guardianIds === [] && Str::isUuid($id) && Student::query()->whereKey($id)->exists()) {
                    // Only a student of the path's school is swapped for the caller (M8): another school's id stays, and is refused.
                    $path = str_replace($id, $access->studentId, $path);
                }
            }

            return $path;
        });
    }

    /**
     * The route parameters of $path, by name, read segment by segment against the route's uri.
     *
     * @return array<string, string>
     */
    private static function pathValues(Route $route, string $path): array
    {
        $uri = explode('/', $route->uri());
        $segments = explode('/', ltrim((string) parse_url($path, PHP_URL_PATH), '/'));
        $values = [];

        foreach ($uri as $i => $part) {
            if (preg_match('/\A\{(\w+)(:\w+)?\??\}\z/', $part, $match) === 1 && isset($segments[$i])) {
                $values[$match[1]] = $segments[$i];
            }
        }

        return $values;
    }

    /**
     * Whether the response is the refusal $status (403 or 404). An API route must also answer with its problem
     * code (school.forbidden, resource.not_found); a web screen answers with the status alone.
     *
     * @param  TestResponse<Response>  $response
     */
    public static function refusedWith(Route $route, TestResponse $response, int $status): bool
    {
        if ($response->getStatusCode() !== $status) {
            return false;
        }

        return self::isWeb($route) || $response->json('code') === ($status === 403 ? 'school.forbidden' : 'resource.not_found');
    }

    /** The first method other than HEAD. */
    public static function method(Route $route): string
    {
        foreach ($route->methods() as $method) {
            if ($method !== 'HEAD') {
                return $method;
            }
        }

        return 'GET';
    }

    /**
     * The route's model parameters (other than the school), from the action's signature.
     *
     * @return array<string, class-string<Model>> parameter name => model class
     */
    public static function modelParameters(Route $route): array
    {
        $models = [];

        // A Livewire page route's action is Livewire's own controller; its parameters are the component's mount().
        $component = $route->getAction('livewire_component');
        $parameters = is_string($component) && method_exists($component, 'mount')
            ? (new ReflectionMethod($component, 'mount'))->getParameters()
            : $route->signatureParameters(['subClass' => Model::class]);

        foreach ($parameters as $parameter) {
            $type = $parameter instanceof ReflectionParameter ? $parameter->getType() : null;
            $class = $type instanceof ReflectionNamedType ? $type->getName() : null;

            // A mount() parameter the route does not have (a form's optional record, on its create route) is not
            // a route parameter: it is never bound from the URL.
            if ($parameter instanceof ReflectionParameter && is_string($class) && is_subclass_of($class, Model::class) && $class !== School::class
                && in_array($parameter->getName(), $route->parameterNames(), true)) {
                $models[$parameter->getName()] = $class;
            }
        }

        return $models;
    }

    /**
     * Route parameters (other than the school) that the action does not bind to a typed model. The 404 probe
     * can only make "another school's record" for a model parameter, so any other kind would go unprobed.
     *
     * @return list<string>
     */
    public static function untypedParameters(Route $route): array
    {
        $models = self::modelParameters($route);
        $untyped = [];

        foreach ($route->parameterNames() as $name) {
            if (is_string($name) && $name !== 'school' && ! isset($models[$name])) {
                $untyped[] = $name;
            }
        }

        return $untyped;
    }

    /**
     * The path of the route for $school, with a fresh record of that school for every model parameter (or the
     * given records).
     *
     * @param  array<string, Model>  $records  parameter name => record to use instead of a new one
     */
    public static function pathFor(Route $route, School $school, array $records = []): string
    {
        $path = '/'.$route->uri();

        if (($untyped = self::untypedParameters($route)) !== []) {
            throw new LogicException("/{$route->uri()} takes {".implode('}, {', $untyped).'} without a typed model; the route walkers cannot probe it.');
        }

        $parameters = [];
        foreach (self::modelParameters($route) as $name => $class) {
            $record = $records[$name] ?? self::makeIn($school, $class);
            $key = $record->getRouteKey();
            $parameters[$name] = is_string($key) || is_int($key) ? (string) $key : throw new LogicException("[{$class}] has no route key.");
        }

        $parameters['school'] = $route->bindingFieldFor('school') === 'slug' ? $school->slug : $school->id;

        // A signed route (a file download) is called with a valid signature, as its links are, so the probes reach
        // the tenant, permission and binding checks behind it instead of stopping at the signature.
        if (in_array('signed', $route->gatherMiddleware(), true)) {
            return self::signedUrlFor((string) $route->getName(), $parameters);
        }

        foreach ($parameters as $name => $value) {
            $path = str_replace('{'.$name.'}', $value, $path);
        }

        return $path;
    }

    /**
     * A link to the named route signed for five minutes, as FileStore::temporaryUrl() makes them.
     *
     * @param  array<string, string>  $parameters
     */
    public static function signedUrlFor(string $name, array $parameters): string
    {
        return URL::temporarySignedRoute($name, now()->addMinutes(5), $parameters);
    }

    /**
     * A persisted record of $class in $school, from its factory.
     *
     * @param  class-string<Model>  $class
     */
    public static function makeIn(School $school, string $class): Model
    {
        return app(CurrentSchool::class)->run($school, function () use ($class): Model {
            $make = [$class, 'factory'];
            $factory = is_callable($make) ? $make() : null;

            if (! $factory instanceof Factory) {
                throw new LogicException("[{$class}] needs a factory for the route walkers.");
            }

            $model = $factory->create();

            return $model instanceof $class ? $model : throw new LogicException("[{$class}] factory made something else.");
        });
    }
}
