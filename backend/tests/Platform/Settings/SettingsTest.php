<?php

declare(strict_types=1);

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Database\Transactions;
use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Money\Money;
use App\Platform\Numbering\NumberFormat;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\InvalidSettingValue;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\SettingDefinition;
use App\Platform\Settings\SettingDefinitions;
use App\Platform\Settings\Settings;
use App\Platform\Settings\SettingType;
use App\Platform\Settings\UnregisteredSetting;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

afterEach(function (): void {
    ActsInSchool::none();
});

/** SaveSetting as a school admin of $school (the Platform's settings need settings.school.manage). */
function saveSettingIn(School $school, string $key, mixed $value, ?string $reason = null): void
{
    /** @var array<string, User> $admins */
    static $admins = [];
    $admins[$school->id] ??= ActsInSchool::userWithRole($school, Role::SchoolAdmin);

    try {
        ActsInSchool::signedIn($school, $admins[$school->id]);
        app(SaveSetting::class)->handle($key, $value, $reason);
    } finally {
        ActsInSchool::none();
    }
}

it('reading an unregistered setting throws', function (): void {
    [$a] = twoSchools();

    expect(fn () => inSchool($a, fn () => app(Settings::class)->get('no.such.key')))->toThrow(UnregisteredSetting::class)
        ->and(fn () => saveSettingIn($a, 'no.such.key', 'x'))->toThrow(UnregisteredSetting::class);
});

it('returns the registered default until a value is saved', function (): void {
    $a = School::factory()->create(['name' => 'Pine Ridge Higher Secondary School']);

    // The computed default: the first 20 characters of the school's name; a plain default otherwise.
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('Pine Ridge Higher Se')
        ->and(inSchool($a, fn () => app(Settings::class)->get('school.address_lines')))->toBe([]);

    saveSettingIn($a, 'school.short_name', 'PRHSS');
    saveSettingIn($a, 'school.address_lines', ['Post Box 12', 'Thimphu']);

    // Read back in the same request (the memo is invalidated by the write) and from a fresh one.
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('PRHSS');
    app()->forgetScopedInstances();
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('PRHSS')
        ->and(inSchool($a, fn () => app(Settings::class)->get('school.address_lines')))->toBe(['Post Box 12', 'Thimphu']);

    // A second save updates the one row.
    saveSettingIn($a, 'school.short_name', 'PR School');
    expect(inSchool($a, fn () => SchoolSetting::query()->where('key', 'school.short_name')->count()))->toBe(1)
        ->and(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('PR School');
});

it('a setting change is audited', function (): void {
    [$a] = twoSchools();

    saveSettingIn($a, 'school.short_name', 'First');
    saveSettingIn($a, 'school.short_name', 'Second', 'The board renamed us');

    $row = inSchool($a, fn (): SchoolSetting => SchoolSetting::query()->where('key', 'school.short_name')->firstOrFail());
    $events = inSchool($a, fn (): array => auditTrail($row->id));

    expect(array_map(fn (AuditEvent $event): string => $event->action, $events))->toBe(['platform.school_setting.created', 'platform.school_setting.updated'])
        ->and($events[0]->after)->toMatchArray(['key' => 'school.short_name', 'value' => 'First'])
        ->and($events[1]->before)->toBe(['value' => 'First'])
        ->and($events[1]->after)->toBe(['value' => 'Second'])
        ->and($events[1]->reason)->toBe('The board renamed us');

    // Saving the same value again changes nothing and writes nothing.
    saveSettingIn($a, 'school.short_name', 'Second');
    expect(inSchool($a, fn (): array => auditTrail($row->id)))->toHaveCount(2);
});

it('refuses a value of the wrong type as a field error', function (string $key, mixed $value): void {
    [$a] = twoSchools();

    expect(refusedWith(fn () => saveSettingIn($a, $key, $value)))->toBe("{$key}|settings.invalid")
        ->and(inSchool($a, fn () => SchoolSetting::query()->count()))->toBe(0);
})->with([
    'an int for a string' => ['school.short_name', 12],
    'a string for a list' => ['school.address_lines', 'Thimphu'],
    'a map for a list' => ['school.address_lines', ['a' => 'Thimphu']],
    'a list of non-strings' => ['school.address_lines', [1, 2]],
    'a string past its rule' => ['school.short_name', str_repeat('x', 21)],
    'a blank string' => ['school.short_name', ''],
    'null' => ['school.short_name', null],
]);

it('checks every type, and refuses a manifest default of the wrong type', function (): void {
    $types = [
        'int' => [[3, true], ['3', false], [1.5, false]],
        'bool' => [[true, true], [1, false], ['true', false]],
        'string' => [['x', true], [1, false]],
        'date' => [['2026-03-01', true], ['2026-02-30', false], ['1 March', false]],
        'money' => [[1_400_000, true], [-1, false], [14000.5, false]],
        'list' => [[['a'], true], [[], true], [['a' => 'b'], false]],
    ];

    foreach ($types as $type => $cases) {
        foreach ($cases as [$value, $valid]) {
            expect(SettingType::from($type)->accepts($value))->toBe($valid, "{$type} ".json_encode($value));
        }
    }

    expect(fn () => ModuleManifest::fromArray([
        'key' => 'good', 'tier' => 'feature', 'provider' => GoodServiceProvider::class,
        'settings' => ['good.limit' => ['type' => 'int', 'default' => 'ten']],
    ]))->toThrow(InvalidSettingValue::class);

    // A module's keys start with its own key.
    expect(fn () => ModuleManifest::fromArray([
        'key' => 'good', 'tier' => 'feature', 'provider' => GoodServiceProvider::class,
        'settings' => ['other.limit' => ['type' => 'int', 'default' => 10]],
    ]))->toThrow(InvalidArgumentException::class);
});

it('reads a module\'s own registered setting', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();

    expect(inSchool($a, fn () => app(Settings::class)->bool('annex.ready')))->toBeFalse();
    saveSettingIn($a, 'annex.ready', true);
    expect(inSchool($a, fn () => app(Settings::class)->bool('annex.ready')))->toBeTrue();
});

it('reads one setting afresh past the request\'s memo with fresh()', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();
    saveSettingIn($a, 'annex.fee_cap', 1_400_000);

    inSchool($a, function (): void {
        $settings = app(Settings::class);
        expect($settings->money('annex.fee_cap'))->toEqual(Money::chhetrum(1_400_000))
            ->and($settings->bool('annex.ready'))->toBeFalse();

        // Another request saves new values (here, round the model, so nothing forgets the memo).
        DB::table('school_settings')->where('key', 'annex.fee_cap')->update(['value' => '1500000']);
        DB::table('school_settings')->insert(['id' => (string) Str::uuid7(), 'school_id' => app(CurrentSchool::class)->require()->id, 'key' => 'annex.ready', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);

        // The memo still answers; fresh() reads the one key again, and only that key.
        expect($settings->money('annex.fee_cap'))->toEqual(Money::chhetrum(1_400_000))
            ->and($settings->fresh('annex.fee_cap')->money('annex.fee_cap'))->toEqual(Money::chhetrum(1_500_000))
            ->and($settings->bool('annex.ready'))->toBeFalse()
            ->and($settings->fresh('annex.ready')->bool('annex.ready'))->toBeTrue();
    });
});

it('reads a money setting as Money, stored as chhetrum', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();

    expect(inSchool($a, fn () => app(Settings::class)->money('annex.fee_cap')))->toEqual(Money::ngultrum(14_000));
    saveSettingIn($a, 'annex.fee_cap', 1_400_050);
    expect(inSchool($a, fn () => app(Settings::class)->money('annex.fee_cap')))->toEqual(Money::chhetrum(1_400_050))
        ->and(inSchool($a, fn () => SchoolSetting::query()->where('key', 'annex.fee_cap')->value('value')))->toBe(1_400_050);
});

it('reads a nullable setting as null until it is saved, and again once it is cleared', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();
    $read = fn (): array => inSchool($a, fn (): array => [
        app(Settings::class)->dateOrNull('annex.starts_on')?->toDateString(),
        app(Settings::class)->intOrNull('annex.seat_cap'),
        app(Settings::class)->moneyOrNull('annex.top_up'),
    ]);

    expect($read())->toBe([null, null, null])
        // The non-null readers never read a null: a missing limit is loud.
        ->and(fn () => inSchool($a, fn () => app(Settings::class)->date('annex.starts_on')))->toThrow(LogicException::class)
        ->and(fn () => inSchool($a, fn () => app(Settings::class)->int('annex.seat_cap')))->toThrow(LogicException::class)
        ->and(fn () => inSchool($a, fn () => app(Settings::class)->money('annex.top_up')))->toThrow(LogicException::class);

    saveSettingIn($a, 'annex.starts_on', '2027-01-01');
    saveSettingIn($a, 'annex.seat_cap', 40);
    saveSettingIn($a, 'annex.top_up', 50_000);
    expect($read())->toEqual(['2027-01-01', 40, Money::ngultrum(500)])
        ->and(inSchool($a, fn () => app(Settings::class)->date('annex.starts_on')->toDateString()))->toBe('2027-01-01');

    // Cleared: stored as null, read as null (not as a value of the wrong type).
    saveSettingIn($a, 'annex.starts_on', null);
    app()->forgetScopedInstances();
    expect(inSchool($a, fn () => app(Settings::class)->dateOrNull('annex.starts_on')))->toBeNull()
        ->and(inSchool($a, fn () => app(Settings::class)->get('annex.starts_on')))->toBeNull()
        ->and(inSchool($a, fn () => SchoolSetting::query()->where('key', 'annex.starts_on')->count()))->toBe(1);

    // The OrNull readers read a set value of a setting that is not nullable as it is.
    expect(inSchool($a, fn () => app(Settings::class)->moneyOrNull('annex.fee_cap')))->toEqual(Money::ngultrum(14_000));
});

it('refuses null for a setting that is not nullable: as a default and as a save', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();

    foreach (['date' => null, 'int' => null, 'money' => null] as $type => $default) {
        expect(fn () => SettingDefinition::fromArray('good.x', ['type' => $type, 'default' => $default]))->toThrow(InvalidSettingValue::class);
    }
    expect(fn () => SettingDefinition::fromArray('good.x', ['type' => 'date', 'default' => null, 'nullable' => 'yes']))
        ->toThrow(InvalidSettingValue::class, 'nullable must be true or false')
        ->and(SettingDefinition::fromArray('good.x', ['type' => 'date', 'default' => null, 'nullable' => true])->nullable)->toBeTrue()
        ->and(SettingDefinition::fromArray('good.x', ['type' => 'date', 'default' => '2027-01-01'])->nullable)->toBeFalse();

    expect(refusedWith(fn () => saveSettingIn($a, 'annex.fee_cap', null)))->toBe('annex.fee_cap|settings.invalid')
        ->and(inSchool($a, fn () => SchoolSetting::query()->count()))->toBe(0);

    // A nullable setting still refuses a value of the wrong type.
    expect(refusedWith(fn () => saveSettingIn($a, 'annex.starts_on', '1 March')))->toBe('annex.starts_on|settings.invalid');
});

it('keeps a write-once setting once it holds a value, until clearForReset() takes it back to its default', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();
    $read = fn (): ?string => inSchool($a, fn (): ?string => app(Settings::class)->dateOrNull('annex.opened_on')?->toDateString());

    // From null it is saved once; saving the same value again is no change.
    saveSettingIn($a, 'annex.opened_on', '2027-01-01');
    saveSettingIn($a, 'annex.opened_on', '2027-01-01');
    expect($read())->toBe('2027-01-01')
        ->and(refusedWith(fn () => saveSettingIn($a, 'annex.opened_on', '2027-02-01')))->toBe('annex.opened_on|settings.write_once')
        ->and(refusedWith(fn () => saveSettingIn($a, 'annex.opened_on', null)))->toBe('annex.opened_on|settings.write_once')
        ->and($read())->toBe('2027-01-01');

    // clearForReset() (a platform owner's reset, from the console) removes the stored row, audited with its reason.
    inSchool($a, fn () => app(SaveSetting::class)->clearForReset('annex.opened_on', 'Typed the wrong year'));
    app()->forgetScopedInstances();
    expect($read())->toBeNull()
        ->and(inSchool($a, fn (): int => SchoolSetting::query()->where('key', 'annex.opened_on')->count()))->toBe(0)
        ->and(inSchool($a, fn (): ?string => AuditEvent::query()->where('action', 'platform.school_setting.deleted')->sole()->reason))->toBe('Typed the wrong year');
    saveSettingIn($a, 'annex.opened_on', '2026-01-01');
    expect($read())->toBe('2026-01-01');

    // Clearing what was never stored writes nothing; a manifest's writeOnce must be a bool.
    inSchool($a, fn () => app(SaveSetting::class)->clearForReset('annex.starts_on'));
    expect(fn () => SettingDefinition::fromArray('good.x', ['type' => 'date', 'default' => null, 'writeOnce' => 'yes']))->toThrow(InvalidSettingValue::class, 'writeOnce must be true or false')
        ->and(SettingDefinition::fromArray('good.x', ['type' => 'date', 'default' => null, 'nullable' => true, 'writeOnce' => true])->writeOnce)->toBeTrue()
        ->and(SettingDefinition::fromArray('good.x', ['type' => 'date', 'default' => null, 'nullable' => true])->writeOnce)->toBeFalse();
});

it('keeps one school\'s settings from another', function (): void {
    [$a, $b] = twoSchools();
    $b->forceFill(['name' => 'Second School'])->save();

    saveSettingIn($a, 'school.short_name', 'School A');

    expect(inSchool($b, fn () => app(Settings::class)->string('school.short_name')))->toBe('Second School')
        ->and(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('School A')
        ->and(inSchool($b, fn () => SchoolSetting::query()->count()))->toBe(0);

    // Saving in B makes B's own row; A's is untouched.
    saveSettingIn($b, 'school.short_name', 'School B');
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('School A')
        ->and(inSchool($b, fn () => app(Settings::class)->string('school.short_name')))->toBe('School B');
});

it('throws on a stored value of the wrong type, naming the key and the school', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => SchoolSetting::factory()->create(['key' => 'school.short_name', 'value' => 12]));

    expect(fn () => inSchool($a, fn () => app(Settings::class)->get('school.short_name')))
        ->toThrow(LogicException::class, "The setting [school.short_name] of school [{$a->id}] holds a value that is not a string.");
});

it('reads a stored value of the right type as it is: the rules gate writes, not reads', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => SchoolSetting::factory()->create(['key' => 'school.short_name', 'value' => str_repeat('x', 25)]));

    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe(str_repeat('x', 25));
});

it('enforces a setting\'s own permission on save', function (): void {
    [$a] = twoSchools();
    $principal = ActsInSchool::userWithRole($a, Role::Principal);

    $asPrincipal = function () use ($a, $principal): void {
        try {
            ActsInSchool::signedIn($a, $principal);
            app(SaveSetting::class)->handle('school.short_name', 'Nope');
        } finally {
            ActsInSchool::none();
        }
    };

    expect($asPrincipal)->toThrow(AuthorizationException::class)
        // A job or the console has no signed-in access.
        ->and(fn () => inSchool($a, fn () => app(SaveSetting::class)->handle('school.short_name', 'Nope')))->toThrow(AuthorizationException::class)
        ->and(inSchool($a, fn () => SchoolSetting::query()->count()))->toBe(0);

    saveSettingIn($a, 'school.short_name', 'Allowed');
    expect(inSchool($a, fn () => app(Settings::class)->string('school.short_name')))->toBe('Allowed');

    // A module's setting may name one of the module's own permissions or a Platform one, and nothing else.
    $manifest = fn (string|array $permission): ModuleManifest => ModuleManifest::fromArray([
        'key' => 'good', 'tier' => 'feature', 'provider' => GoodServiceProvider::class,
        'permissions' => ['good.manage' => 'permission.good.manage'],
        'settings' => ['good.limit' => ['type' => 'int', 'default' => 10, 'permission' => $permission]],
    ]);
    expect($manifest('settings.money.manage')->settings['good.limit']->permissions)->toBe(['settings.money.manage'])
        ->and(fn () => $manifest('good.nope'))->toThrow(InvalidArgumentException::class)
        // Or any of a list (C13 carry 5: the reminder schedule is the accountant's and the money settings'), each
        // one the module's own or a Platform one.
        ->and($manifest(['good.manage', 'settings.money.manage'])->settings['good.limit']->permissions)->toBe(['good.manage', 'settings.money.manage'])
        ->and(fn () => $manifest(['good.manage', 'good.nope']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $manifest([]))->toThrow(InvalidSettingValue::class)
        ->and(fn () => $manifest(['good.manage', 7]))->toThrow(InvalidSettingValue::class);
});

/*
 * Two connections, as two requests: another process, holding the school's settings lock, inserts the key's first row
 * and keeps it uncommitted. This connection's save waits for the lock, then finds that row and updates it: one row,
 * this value, and no duplicate-key error.
 */
it('updates the row another request inserted first, when the two first saves race', function (): void {
    Fixtures::enableSwitchableModules();
    $original = DB::getDefaultConnection();
    $config = config("database.connections.{$original}");
    config(['database.connections.race_a' => $config]);
    $current = app(CurrentSchool::class);
    $school = null;
    $holder = null;

    try {
        DB::setDefaultConnection('race_a');
        // No wrapping transaction on race_a (as RaceConnection): SaveSetting's own transaction is one of its own.
        Transactions::useTestBaseline(0);
        $school = School::factory()->create();

        $script = <<<'PHP'
            $c = json_decode((string) getenv('RACE'), true);
            $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'] ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->prepare("select set_config('app.school_id', ?, false)")->execute([$c['school']]);
            $pdo->beginTransaction();
            // The same lock SaveSetting takes, so this stands for another request's SaveSetting.
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['school_settings:'.$c['school']]);
            $pdo->prepare("insert into school_settings (id, school_id, key, value, created_at, updated_at) values (?, ?, 'annex.ready', 'false', now(), now())")->execute([$c['id'], $c['school']]);
            $pdo->query("set application_name = 'setting_race_holder'");
            $pdo->query('select pg_sleep(1)');
            $pdo->commit();
            PHP;
        $db = is_array($config) ? $config : [];
        $env = ['RACE' => (string) json_encode([
            'host' => $db['host'] ?? '127.0.0.1', 'port' => $db['port'] ?? 5432, 'database' => $db['database'] ?? '',
            'username' => $db['username'] ?? '', 'password' => $db['password'] ?? '',
            'school' => $school->id, 'id' => (string) Str::uuid7(),
        ])] + getenv();
        $holder = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        expect($holder)->not->toBeFalse();

        $holding = false;
        for ($i = 0; $i < 250 && ! $holding; $i++) {
            usleep(20000);
            $holding = DB::scalar("select count(*) from pg_stat_activity where application_name = 'setting_race_holder' and state = 'active' and query like '%pg_sleep%'") === 1;
        }
        expect($holding)->toBeTrue('the holder process never inserted its row');

        $current->set($school);
        $started = microtime(true);
        app(SaveSetting::class)->handle('annex.ready', true);

        expect(microtime(true) - $started)->toBeGreaterThan(0.3) // it waited for the holder's commit
            ->and(SchoolSetting::query()->where('key', 'annex.ready')->count())->toBe(1)
            ->and(app(Settings::class)->bool('annex.ready'))->toBeTrue();
    } finally {
        if (is_resource($holder)) {
            proc_close($holder);
        }
        if ($school instanceof School) {
            DB::setDefaultConnection('race_a');
            $current->set($school);
            SchoolSetting::query()->delete();
            $current->clear();
            ActsInSchool::purgeAudit($school);
            ActsInSchool::purgeRoles($school);
            $school->delete();
        }
        DB::setDefaultConnection($original);
        Transactions::useTestBaseline(DB::transactionLevel());
        DB::purge('race_a');
    }
});

it('checks a default against its rules when the settings are first read, not while the manifests load', function (): void {
    // A manifest is read while the providers register, before the validator exists: only the type is checked then.
    $definition = SettingDefinition::fromArray('good.x', ['type' => 'string', 'default' => 'JV-{000}-{000}', 'rules' => [NumberFormat::rule('FY')]]);

    expect(fn () => $definition->checkDefault())->toThrow(InvalidSettingValue::class, 'has a default that does not pass its rules')
        ->and(fn () => SettingDefinition::fromArray('good.x', ['type' => 'string', 'default' => 7]))->toThrow(InvalidSettingValue::class, 'not a valid string');

    // Every registered setting's default passes its own rules.
    expect(fn () => new SettingDefinitions(app(ModuleList::class)))->not->toThrow(InvalidSettingValue::class);
});

it('reads every setting definition while the app boots, so a bad default fails at boot', function (): void {
    // AppServiceProvider::boot() resolves them once (the validator exists by then); the app under test booted so.
    expect(app()->resolved(SettingDefinitions::class))->toBeTrue();
});
