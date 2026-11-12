<?php

declare(strict_types=1);

use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\get;

it('boots', fn () => get('/up')->assertOk());

it('runs in UTC', fn () => expect(config('app.timezone'))->toBe('UTC'));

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
