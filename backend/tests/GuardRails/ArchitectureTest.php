<?php

declare(strict_types=1);

use App\Platform\Modules\ModuleRegistry;
use Tests\Fixtures\Jobs\BadQueuedJob;
use Tests\Fixtures\Jobs\BadQueuedMailable;
use Tests\Fixtures\Jobs\BadQueuedNotification;
use Tests\Fixtures\Jobs\RecordsSchoolJob;
use Tests\Fixtures\Livewire\SavesModelDirectly;
use Tests\Fixtures\Livewire\UnlockedId;
use Tests\Support\ArchitectureRules;
use Tests\Support\ClassFinder;
use Tests\Support\Fixtures;
use Tests\Support\LivewireWalker;
use Tests\Support\SourceFile;

/**
 * Parsed once per process; the rules only read them.
 *
 * @return list<SourceFile>
 */
function appFiles(): array
{
    return SourceFile::cached(['app']);
}

/**
 * @return list<SourceFile>
 */
function codeFiles(): array
{
    return SourceFile::cached(['app', 'routes', 'database', 'bootstrap', 'resources', 'tests']);
}

/**
 * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>
 */
function realModules(): array
{
    return ArchitectureRules::modules(ModuleRegistry::all());
}

/**
 * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>
 */
function fixtureModules(): array
{
    Fixtures::enable();

    return ArchitectureRules::modules(Fixtures::modules());
}

afterEach(fn () => Fixtures::disable());

// --- Module boundaries (generated from the manifests) -------------------------------------

/**
 * The modules with their dependsOn lists replaced, keyed by position.
 *
 * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>  $modules
 * @param  array<int, list<string>>  $dependencies
 * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>
 */
function withDependencies(array $modules, array $dependencies): array
{
    $result = [];

    foreach ($modules as $index => $module) {
        $result[] = [...$module, 'dependsOn' => $dependencies[$index] ?? $module['dependsOn']];
    }

    return $result;
}

it('lets a feature module import another only via Contracts or Events, and only if declared', function (): void {
    expect(realModules())->not->toBeEmpty();
    expect(ArchitectureRules::moduleImports(realModules()))->toBe([]);
    expect(ArchitectureRules::modelsStayInModule(realModules()))->toBe([]);
});

it('finds no dependency cycle between feature modules', function (): void {
    expect(ArchitectureRules::dependencyCycles(realModules()))->toBe([]);
});

it('catches the undeclared import in the Bad fixture module', function (): void {
    $problems = ArchitectureRules::moduleImports(fixtureModules());

    expect($problems)->toHaveCount(1);
    expect($problems[0])->toContain('BadServiceProvider.php')->toContain('does not declare a dependency on [good]');
});

it('requires imports to go through Contracts or Events even when declared', function (): void {
    $modules = withDependencies(fixtureModules(), [1 => ['good']]);

    expect(ArchitectureRules::moduleImports($modules)[0])->toContain('not under Contracts\\ or Events\\');
});

it('catches a dependency cycle and an unknown dependency', function (): void {
    $modules = withDependencies(fixtureModules(), [0 => ['bad'], 1 => ['good', 'nowhere']]);

    expect(ArchitectureRules::dependencyCycles($modules))->toContain('dependency cycle: good -> bad -> good', 'unknown module [nowhere] in a dependsOn list');
});

it('keeps DB::, Poster and other modules out of Http and Livewire namespaces', function (): void {
    expect(array_map(fn (SourceFile $file): string => $file->path, appFiles()))->toContain('app/Http/Controllers/Controller.php');
    expect(ArchitectureRules::thinEntryPoints(appFiles(), realModules()))->toBe([]);
});

it('reports DB, a Poster and another module used by Http and Livewire code', function (): void {
    $files = [
        SourceFile::snippet('app/Modules/People/Http/Api/V1/StudentController.php', 'namespace App\Modules\People\Http\Api\V1; use Illuminate\Support\Facades\DB; use App\Modules\Fees\Models\Fee; use App\Modules\Ledger\Contracts\Poster; class C { function f() { DB::table("x"); } }'),
        SourceFile::snippet('app/Modules/People/Livewire/Screen.php', 'namespace App\Modules\People\Livewire; use App\Modules\People\Models\Student; class Screen {}'),
        SourceFile::snippet('app/Modules/People/Actions/Enrol.php', 'namespace App\Modules\People\Actions; use Illuminate\Support\Facades\DB; class Enrol {}'),
    ];
    $modules = [
        ['key' => 'people', 'namespace' => 'App\Modules\People', 'directory' => 'app/Modules/People', 'dependsOn' => []],
        ['key' => 'fees', 'namespace' => 'App\Modules\Fees', 'directory' => 'app/Modules/Fees', 'dependsOn' => []],
        ['key' => 'ledger', 'namespace' => 'App\Modules\Ledger', 'directory' => 'app/Modules/Ledger', 'dependsOn' => []],
    ];

    $problems = implode("\n", ArchitectureRules::thinEntryPoints($files, $modules));

    expect($problems)->toContain('uses the DB facade')->toContain('Poster')->toContain('module [fees]');
    expect($problems)->not->toContain('Screen.php');
    expect($problems)->not->toContain('Enrol.php');
    // An empty set of Poster classes must not error.
    expect(ArchitectureRules::thinEntryPoints([], $modules))->toBe([]);
});

it('keeps Eloquent relations inside one module', function (): void {
    expect(ArchitectureRules::modelsStayInModule(fixtureModules()))->toBe([]);
});

// --- Livewire rules ------------------------------------------------------------------------

/**
 * Livewire components under app/ (none until Task 12) as parsed sources.
 *
 * @param  array<string, string>  $roots
 * @return list<SourceFile>
 */
function livewireSources(array $roots): array
{
    return array_map(
        fn (string $class): SourceFile => new SourceFile(LivewireWalker::pathOf($class), (string) file_get_contents(SourceFile::root().'/'.LivewireWalker::pathOf($class))),
        LivewireWalker::components($roots),
    );
}

it('makes no model writes in Livewire components', function (): void {
    expect(array_merge([], ...array_map(ArchitectureRules::livewireWrites(...), livewireSources(LivewireWalker::APP))))->toBe([]);
});

it('declares #[Locked] on every public property ending in Id or _id', function (): void {
    expect(array_merge([], ...array_map(ArchitectureRules::livewireUnlockedIds(...), livewireSources(LivewireWalker::APP))))->toBe([]);
});

it('catches the fixture component that saves a model and the one with an unlocked id', function (): void {
    Fixtures::enable();

    expect(LivewireWalker::components(Fixtures::livewireRoots()))->toBe([SavesModelDirectly::class, UnlockedId::class]);

    $load = fn (string $class): SourceFile => livewireSources(['tests/Fixtures/Livewire' => 'Tests\\Fixtures\\Livewire\\'])[$class === SavesModelDirectly::class ? 0 : 1];

    $writes = implode("\n", ArchitectureRules::livewireWrites($load(SavesModelDirectly::class)));

    // One assertion per idiom family, including calls reached through chains.
    foreach (['->save()', '::create()', '->create()', '->firstOrCreate()', '->saveQuietly()', '->updateQuietly()', '->deleteQuietly()', '::destroy()', '->attach()', '->sync()', '->detach()'] as $idiom) {
        expect($writes)->toContain($idiom);
    }
    expect(ArchitectureRules::livewireWrites($load(UnlockedId::class)))->toBe([]);

    $unlocked = ArchitectureRules::livewireUnlockedIds($load(UnlockedId::class));
    expect($unlocked)->toHaveCount(1);
    expect($unlocked[0])->toContain('$studentId');
    expect($unlocked[0])->not->toContain('guardedId');
    expect(ArchitectureRules::livewireUnlockedIds($load(SavesModelDirectly::class)))->toBe([]);
});

it('flags every banned write call in a component, however it is reached', function (): void {
    $instance = ['save', 'update', 'delete', 'forceDelete', 'insert', 'upsert', 'increment', 'decrement', 'forceFill', 'push', 'create', 'createMany', 'updateOrCreate', 'firstOrCreate', 'saveQuietly', 'updateQuietly', 'deleteQuietly', 'attach', 'sync', 'detach', 'syncWithoutDetaching', 'toggle'];
    $static = ['create', 'forceCreate', 'insert', 'upsert', 'updateOrCreate', 'firstOrCreate', 'destroy'];

    $code = 'namespace App\Livewire; class C { function f($m) { '
        .implode(' ', array_map(fn (string $call): string => "\$m->{$call}();", $instance))
        .' '.implode(' ', array_map(fn (string $call): string => "Foo::{$call}([]);", $static))
        .' Foo::query()->create([]); $this->school->students()->create([]); } }';

    expect(ArchitectureRules::livewireWrites(SourceFile::snippet('app/Livewire/C.php', $code)))->toHaveCount(count($instance) + count($static) + 2);
    // Reads stay allowed.
    expect(ArchitectureRules::livewireWrites(SourceFile::snippet('app/Livewire/D.php', 'namespace App\Livewire; class D { function f($m) { $m->get(); Foo::query()->where("a", 1)->first(); } }')))->toBe([]);
});

// --- Banned calls and classes --------------------------------------------------------------

it('allows DB::table, DB::statement, withoutGlobalScope only in Platform and */Queries', function (): void {
    expect(ArchitectureRules::rawDatabaseAccess(appFiles()))->toBe([]);
});

it('catches raw database access outside Platform and Queries', function (): void {
    $code = 'namespace App\Modules\Fees\Actions; use Illuminate\Support\Facades\DB; class A { function f() { DB::table("x"); DB::statement("y"); Fee::withoutGlobalScope(S::class)->get(); $q->withoutGlobalScopes(); } }';

    expect(ArchitectureRules::rawDatabaseAccess([
        SourceFile::snippet('app/Modules/Fees/Actions/A.php', $code),
        SourceFile::snippet('app/Modules/Fees/Queries/A.php', $code),
        SourceFile::snippet('app/Platform/Database/A.php', $code),
    ]))->toHaveCount(4);
});

it('makes every ShouldQueue class extend SchoolJob or PlatformJob, and no Mailable or Notification is ShouldQueue', function (): void {
    expect(ClassFinder::classes(['app' => 'App\\']))->not->toBeEmpty();
    expect(ArchitectureRules::queuedClasses(ClassFinder::classes(['app' => 'App\\'])))->toBe([]);
});

it('catches a queued class that skips the base jobs and a self-queued mailable or notification', function (): void {
    $problems = ArchitectureRules::queuedClasses([BadQueuedJob::class, BadQueuedMailable::class, BadQueuedNotification::class, RecordsSchoolJob::class]);

    expect($problems)->toHaveCount(3);
    expect(implode("\n", $problems))->toContain(BadQueuedJob::class)->toContain(BadQueuedMailable::class)->toContain(BadQueuedNotification::class);
    expect(implode("\n", $problems))->not->toContain(RecordsSchoolJob::class);
});

it('bans SoftDeletes everywhere, env() outside config, and the Cache facade in Modules', function (): void {
    expect(ArchitectureRules::softDeletes(codeFiles()))->toBe([]);
    expect(ArchitectureRules::envOutsideConfig(codeFiles()))->toBe([]);
    expect(ArchitectureRules::cacheFacadeInModules(SourceFile::cached(['app/Modules'])))->toBe([]);
});

it('catches SoftDeletes, env() and the Cache facade', function (): void {
    expect(ArchitectureRules::softDeletes([
        SourceFile::snippet('app/Models/A.php', 'namespace App\Models; use Illuminate\Database\Eloquent\SoftDeletes; class A { use SoftDeletes; }'),
        SourceFile::snippet('database/migrations/m.php', '$table->softDeletes(); $q->withTrashed();'),
    ]))->toHaveCount(3);
    expect(ArchitectureRules::envOutsideConfig([SourceFile::snippet('app/A.php', 'namespace App; class A { function f() { return env("X"); } }')]))->toHaveCount(1);
    expect(ArchitectureRules::cacheFacadeInModules([SourceFile::snippet('app/Modules/Fees/A.php', 'namespace App\Modules\Fees; use Illuminate\Support\Facades\Cache; class A { function f() { Cache::get("x"); } }')]))->toHaveCount(1);
});

it('bans Carbon::today, today() and now()->toDateString() outside SchoolClock', function (): void {
    expect(ArchitectureRules::clockCalls(codeFiles()))->toBe([]);
});

it('catches the banned clock calls but not SchoolClock itself', function (): void {
    $code = 'namespace App; use Illuminate\Support\Carbon; class A { function f() { Carbon::today(); today(); now()->toDateString(); Carbon::now()->toDateString(); now()->toDateTimeString(); } }';

    expect(ArchitectureRules::clockCalls([
        SourceFile::snippet('app/Modules/Fees/A.php', $code),
        SourceFile::snippet('app/Platform/Tenancy/SchoolClock.php', $code),
    ]))->toHaveCount(4);
});

// --- Identity and owner internals ----------------------------------------------------------

it('keeps Modules away from UserIdentifier, SchoolLogin, ContactDirectory and the identity_* function names', function (): void {
    $problems = array_filter(ArchitectureRules::identityAccess(SourceFile::cached(['app/Modules'])));

    expect($problems)->toBe([]);
});

it('lets only Platform\\Identity reference UserIdentifier and the identity_* function names', function (): void {
    expect(ArchitectureRules::identityAccess(appFiles()))->toBe([]);
});

it('lets only Platform\\Identity and Platform\\Authorization reference SchoolLogin', function (): void {
    expect(ArchitectureRules::identityAccess(appFiles()))->toBe([]);
});

it('lets only Platform\\Owner reference owner_usage_counts and support_grants_active', function (): void {
    expect(ArchitectureRules::identityAccess(appFiles()))->toBe([]);
});

it('catches identity and owner internals used in the wrong place', function (): void {
    $problems = implode("\n", ArchitectureRules::identityAccess([
        SourceFile::snippet('app/Modules/People/A.php', 'namespace App\Modules\People; use App\Platform\Identity\Models\UserIdentifier; use App\Platform\Identity\ContactDirectory; class A { const Q = "select * from identity_contact_known(1)"; }'),
        SourceFile::snippet('app/Platform/Tenancy/B.php', 'namespace App\Platform\Tenancy; use App\Platform\Identity\Models\UserIdentifier; use App\Platform\Identity\Models\SchoolLogin; class B { const Q = "select owner_usage_counts()"; }'),
        SourceFile::snippet('app/Platform/Identity/Ok.php', 'namespace App\Platform\Identity; use App\Platform\Identity\Models\UserIdentifier; use App\Platform\Identity\Models\SchoolLogin; class Ok { const Q = "select identity_contact_known(1)"; }'),
        SourceFile::snippet('app/Platform/Authorization/Ok.php', 'namespace App\Platform\Authorization; use App\Platform\Identity\Models\SchoolLogin; class Ok {}'),
        SourceFile::snippet('app/Platform/Owner/Ok.php', 'namespace App\Platform\Owner; class Ok { const Q = "select support_grants_active()"; }'),
    ]));

    expect($problems)
        ->toContain('app/Modules/People/A.php:1 module code uses UserIdentifier')
        ->toContain('module code uses ContactDirectory')
        ->toContain('app/Modules/People/A.php mentions an identity_* function')
        ->toContain('app/Platform/Tenancy/B.php:1 only Platform\\Identity may use UserIdentifier')
        ->toContain('app/Platform/Tenancy/B.php:1 only Platform\\Identity and Platform\\Authorization may use SchoolLogin')
        ->toContain('app/Platform/Tenancy/B.php mentions owner_usage_counts');
    expect($problems)->not->toContain('Ok.php');
});

it('catches the school_logins table named outside Platform\\Identity and Platform\\Authorization', function (): void {
    $problems = implode("\n", ArchitectureRules::identityAccess([
        SourceFile::snippet('app/Modules/People/Q.php', 'namespace App\Modules\People; use Illuminate\Support\Facades\DB; class Q { function f() { return DB::table("school_logins")->count(); } }'),
        SourceFile::snippet('app/Platform/Tenancy/R.php', 'namespace App\Platform\Tenancy; class R { const Q = "delete from school_logins where user_id = ?"; }'),
        SourceFile::snippet('app/Platform/Identity/Ok.php', 'namespace App\Platform\Identity; class Ok { const Q = "select * from school_logins"; }'),
        SourceFile::snippet('app/Platform/Authorization/Ok.php', 'namespace App\Platform\Authorization; class Ok { const Q = "select * from school_logins"; }'),
        SourceFile::snippet('app/Modules/People/Database/Migrations/2026_01_01_000000_x.php', 'return new class { const T = "school_logins"; };'),
    ]));

    expect($problems)
        ->toContain('app/Modules/People/Q.php names the school_logins table')
        ->toContain('app/Platform/Tenancy/R.php names the school_logins table');
    expect($problems)->not->toContain('Ok.php');
    expect($problems)->not->toContain('Migrations');
});

it('keeps Platform from importing anything in Modules', function (): void {
    expect(ArchitectureRules::platformImportsModules(SourceFile::cached(['app/Platform'])))->toBe([]);
});

it('catches Platform importing a module', function (): void {
    expect(ArchitectureRules::platformImportsModules([
        SourceFile::snippet('app/Platform/X.php', 'namespace App\Platform; use App\Modules\People\Models\Student; class X {}'),
    ]))->toHaveCount(1);
});

// --- Naming --------------------------------------------------------------------------------

it('bans the word teacher in app/, routes/, lang/ and mobile/lib/', function (): void {
    $directories = ['app', 'routes', 'lang', 'database', 'resources', 'config', 'bootstrap', 'tests', '../mobile/lib'];

    expect(ArchitectureRules::bannedWord($directories, ['tests/GuardRails/ArchitectureTest.php']))->toBe([]);
});

it('catches the banned word in every identifier form, and skips missing directories', function (): void {
    $word = 'teach'.'er';
    $title = ucfirst($word);
    $upper = strtoupper($word);

    $hits = [
        "Our {$title}s are great", "a {$word}.", "{$word}_id", "\${$word}Id", "{$title}Controller", "{$word}.view",
        "{$upper}S", "{$upper}_ROLE", "is{$title}", "{$title}", "'{$word}s'",
    ];
    $misses = ["{$word}less", "pre{$word}", "{$word}ship", 'facilitator_id', 'FacilitatorController'];

    foreach ($hits as $text) {
        expect(ArchitectureRules::containsBannedWord($text))->toBeTrue($text);
    }

    foreach ($misses as $text) {
        expect(ArchitectureRules::containsBannedWord($text))->toBeFalse($text);
    }

    $directory = sys_get_temp_dir().'/sms-banned-word-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents($directory.'/a.txt', "class {$title}Controller {}");
    file_put_contents($directory.'/b.txt', 'nothing here');

    try {
        $problems = ArchitectureRules::bannedWord([$directory, '/does/not/exist']);
    } finally {
        array_map('unlink', glob($directory.'/*') ?: []);
        rmdir($directory);
    }

    expect($problems)->toHaveCount(1);
});
