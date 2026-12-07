<?php

declare(strict_types=1);

use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Tenancy\Jobs\Queues;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\get;

it('boots', fn () => get('/up')->assertOk());

// Task 6 found timestamps 7 hours off: the app was UTC but the database session was the server's zone. CI's
// container is UTC anyway, so only this assertion catches a regression on a developer machine.
it('runs in UTC, in the app and in both database sessions', function () {
    expect(config('app.timezone'))->toBe('UTC');

    foreach (['pgsql', 'pgsql_owner'] as $connection) {
        expect(DB::connection($connection)->scalar('show timezone'))->toBe('UTC');
        expect(DB::connection($connection)->scalar("select to_char(timestamptz '2026-01-01 00:00:00+00', 'HH24:MI')"))->toBe('00:00');
    }
});

it('serves every queue from the dev worker, login codes first', function () {
    // SendLoginCode goes to `notifications`; a worker on `default` alone never delivers a code.
    expect(Queues::WORKER_LIST)->toBe('notifications,default,imports');

    $queue = collect(DevCommands::commands())->firstWhere('name', 'queue');
    expect($queue['command'] ?? null)->toBe('php artisan queue:listen --tries=1 --timeout=0 --queue=notifications,default,imports');

    // Heavy reports have their own connection (a longer retry_after) and their own worker.
    $reports = collect(DevCommands::commands())->firstWhere('name', 'reports');
    expect($reports['command'] ?? null)->toBe('php artisan queue:listen reports --tries=1 --timeout=0 --queue=reports');
});

it('refuses a malformed module manifest', function (array $change, string $message) {
    $valid = ['key' => 'probe', 'tier' => 'feature', 'provider' => AppServiceProvider::class];

    expect(ModuleManifest::fromArray($valid)->key)->toBe('probe');
    expect(fn () => ModuleManifest::fromArray([...$valid, ...$change]))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no key' => [['key' => ''], 'non-empty string "key"'],
    'key not a string' => [['key' => 7], 'non-empty string "key"'],
    'unknown tier' => [['tier' => 'premium'], "tier must be 'core' or 'feature'"],
    'provider not a class' => [['provider' => 'App\\Nope'], 'needs a "provider" class'],
    'dependsOn not a list' => [['dependsOn' => 'school'], 'dependsOn must be a list of strings'],
    'dependsOn of non-strings' => [['dependsOn' => [1]], 'dependsOn must be a list of strings'],
    'permissions not a map' => [['permissions' => 'x'], 'permissions must be a map of strings'],
    'permissions of non-strings' => [['permissions' => ['a.b.c' => 1]], 'permissions must be a map of strings'],
    'roleGrants not a map' => [['roleGrants' => 'x'], 'roleGrants must be a map of lists'],
    'roleGrants not keyed by role' => [['roleGrants' => [['a.b.c']]], 'roleGrants must be keyed by role'],
    'nav not a list' => [['nav' => 'x'], 'nav must be a list of entries'],
    'nav of non-entries' => [['nav' => ['x']], 'nav must be a list of entries'],
    'nav entry keyed by number' => [['nav' => [[1 => 'x']]], 'nav entries must be keyed by string'],
    'studentLinks not a list' => [['studentLinks' => 'x'], 'studentLinks must be a list of entries'],
    'studentLink without a route' => [['permissions' => ['probe.view' => 'probe.view'], 'studentLinks' => [['labelKey' => 'probe.tab', 'permission' => 'probe.view']]], 'studentLinks entries need a string route, labelKey and permission'],
    'homeCards not a list' => [['homeCards' => 'x'], 'homeCards'],
    'homeCard not a card' => [['homeCards' => [stdClass::class]], 'home card [stdClass] is not a'],
    'sourceLinks not a list' => [['sourceLinks' => 'x'], 'sourceLinks'],
    'sourceLink not a source link' => [['sourceLinks' => [stdClass::class]], 'source link [stdClass] is not a'],
    'partyLabels not a list' => [['partyLabels' => 'x'], 'partyLabels'],
    'partyLabel not a party label' => [['partyLabels' => [stdClass::class]], 'party label [stdClass] is not a'],
    'settingsLinks not a list' => [['settingsLinks' => 'x'], 'settingsLinks must be a list'],
    'settingsLink to another module\'s route' => [['settingsLinks' => [['route' => 'fees.reminders', 'labelKey' => 'probe.x']]], 'settingsLinks entries need a route of its own'],
    'settingsLink without a label' => [['settingsLinks' => [['route' => 'probe.x']]], 'settingsLinks entries need a route of its own'],
    'bankLineLinks not a list' => [['bankLineLinks' => 'x'], 'bankLineLinks must be a list'],
    'bankLineLink to another module\'s route' => [['permissions' => ['probe.pay' => 'x'], 'bankLineLinks' => [['route' => 'fees.payments.record', 'labelKey' => 'probe.x', 'permission' => 'probe.pay', 'direction' => 'in']]], 'bankLineLinks entries need a route of its own'],
    'bankLineLink with another module\'s permission' => [['bankLineLinks' => [['route' => 'probe.pay', 'labelKey' => 'probe.x', 'permission' => 'fees.payment.record', 'direction' => 'in']]], 'bankLineLinks entries need a route of its own'],
    'bankLineLink with no direction' => [['permissions' => ['probe.pay' => 'x'], 'bankLineLinks' => [['route' => 'probe.pay', 'labelKey' => 'probe.x', 'permission' => 'probe.pay', 'direction' => 'sideways']]], 'bankLineLinks entries need a route of its own'],
    'bankLineLink without a label' => [['bankLineLinks' => [['route' => 'probe.pay']]], 'bankLineLinks entries need a string route'],
    'studentLink with another module\'s permission' => [['studentLinks' => [['route' => 'probe.show', 'labelKey' => 'probe.tab', 'permission' => 'people.student.view']]], 'studentLinks permission [people.student.view] is not one of its permissions'],
]);

it('connects as sms_app', fn () => expect(DB::scalar('select current_user'))->toBe('sms_app'));

it('gives sms_app no bypass, superuser or ownership', function () {
    $roles = DB::table('pg_roles')->where('rolname', 'sms_app');

    expect($roles->value('rolbypassrls'))->toBeFalse();
    expect($roles->value('rolsuper'))->toBeFalse();
    expect(DB::scalar("select count(*) from pg_tables where schemaname = 'public' and tableowner = 'sms_app'"))->toBe(0);
});

it('loads the School and People manifests', function () {
    $manifests = [];
    foreach (ModuleRegistry::all() as $manifest) {
        $manifests[$manifest->key] = $manifest;
    }

    expect(array_keys($manifests))->toContain('school', 'people');
    expect($manifests['school']->tier)->toBe('core')->and($manifests['school']->dependsOn)->toBe([]);
    expect($manifests['people']->tier)->toBe('core')->and($manifests['people']->dependsOn)->toBe(['school']);
});

it('registers module service providers from the registry', function () {
    foreach (ModuleRegistry::all() as $manifest) {
        expect(app()->providerIsLoaded($manifest->provider))->toBeTrue();
    }
});

it('keys users with a UUIDv7', function () {
    $user = User::factory()->create();

    expect($user->id)->toBeString();
    expect(substr($user->id, 14, 1))->toBe('7');
    expect($user->display_name)->not->toBeEmpty();
});
