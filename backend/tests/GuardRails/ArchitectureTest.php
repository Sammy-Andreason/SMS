<?php

declare(strict_types=1);

use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use Tests\Fixtures\Jobs\BadQueuedJob;
use Tests\Fixtures\Jobs\BadQueuedMailable;
use Tests\Fixtures\Jobs\BadQueuedNotification;
use Tests\Fixtures\Jobs\RecordsSchoolJob;
use Tests\Fixtures\Jobs\SkipsParentConstructor;
use Tests\Fixtures\Jobs\TouchesTenantPlatformJob;
use Tests\Fixtures\Livewire\FixtureExportTable;
use Tests\Fixtures\Livewire\FixtureForm;
use Tests\Fixtures\Livewire\FixtureMoneyForm;
use Tests\Fixtures\Livewire\FixtureTable;
use Tests\Fixtures\Livewire\FixtureUploadForm;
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
 * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>
 */
function realModules(): array
{
    return ArchitectureRules::modules(ModuleRegistry::all());
}

/**
 * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>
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
 * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>  $modules
 * @param  array<int, list<string>>  $dependencies
 * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>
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

    // Four files of Bad import Good: the provider, the model that is the modelsStayInModule canary, a factory,
    // and an Action that uses four of Good's classes. Each use is reported, and each for the missing declaration.
    expect(fixtureFindings($problems))->toBe([
        'Actions/ReachesIntoGood.php uses Actions\\DoThing',
        'Actions/ReachesIntoGood.php uses Models\\Thing',
        'Actions/ReachesIntoGood.php uses ThingKind',
        'Actions/ReachesIntoGood.php uses ThingRules',
        'BadServiceProvider.php uses Models\\Thing',
        'Database/Factories/BadThingFactory.php uses Database\\Factories\\ThingFactory',
        'Database/Factories/BadThingFactory.php uses Models\\Thing',
        'Models/BadThing.php uses Models\\Thing',
        'Support/NamesGoodFactory.php uses Database\\Factories\\ThingFactory',
    ]);
    foreach ($problems as $problem) {
        expect($problem)->toContain('does not declare a dependency on [good]');
    }
});

/**
 * Module-import findings about the fixtures, as "<file under Bad> uses <class under Good>", sorted.
 *
 * @param  list<string>  $problems
 * @return list<string>
 */
function fixtureFindings(array $problems): array
{
    $findings = [];

    foreach ($problems as $problem) {
        if (preg_match('~Modules/Bad/([^:]+):\\d+ .* uses \\[Tests\\\\Fixtures\\\\Modules\\\\Good\\\\([^\\]]+)\\]~', $problem, $m) === 1) {
            $findings[] = "{$m[1]} uses {$m[2]}";
        }
    }

    sort($findings);

    return $findings;
}

it('requires imports to go through Contracts or Events even when declared', function (): void {
    $modules = withDependencies(fixtureModules(), [1 => ['good']]);

    expect(ArchitectureRules::moduleImports($modules)[0])->toContain('not under Contracts\\ or Events\\');
});

it('catches a dependency cycle and an unknown dependency', function (): void {
    $modules = withDependencies(fixtureModules(), [0 => ['bad'], 1 => ['good', 'nowhere']]);

    expect(ArchitectureRules::dependencyCycles($modules))->toContain('dependency cycle: good -> bad -> good', 'unknown module [nowhere] in a dependsOn list');
});

/**
 * The modules with some tiers replaced, keyed by position.
 *
 * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>  $modules
 * @param  array<int, string>  $tiers
 * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>
 */
function withTiers(array $modules, array $tiers): array
{
    $result = [];

    foreach ($modules as $index => $module) {
        $result[] = [...$module, 'tier' => $tiers[$index] ?? $module['tier'] ?? 'feature'];
    }

    return $result;
}

// ARCHITECTURE 1.2: a declared core module's models may be read directly (and related to) by the modules above it.
it('lets a module read and relate to the models and root enums of a core module it declares, and nothing else of it', function (): void {
    $modules = withTiers(withDependencies(fixtureModules(), [1 => ['good']]), [0 => 'core']);
    $problems = ArchitectureRules::moduleImports($modules);

    // The boundary of the core tier: Models\ and root enums are readable; an Action and a root class that is
    // not an enum stay internal. If the rule let every class of a core module through, this would be empty.
    expect(fixtureFindings($problems))->toBe([
        'Actions/ReachesIntoGood.php uses Actions\\DoThing',
        'Actions/ReachesIntoGood.php uses ThingRules',
        'Support/NamesGoodFactory.php uses Database\\Factories\\ThingFactory',
    ])
        ->and(implode("\n", $problems))->toContain('not under Contracts\\ or Events\\')
        ->and(ArchitectureRules::modelsStayInModule($modules))->toBe([]);
});

it('keeps the core tier, whose models every module may read, to School and People', function (): void {
    $core = array_values(array_map(
        fn (array $module): string => $module['key'],
        array_filter(realModules(), fn (array $module): bool => ($module['tier'] ?? null) === 'core'),
    ));
    sort($core);

    // Marking a module core opens its models to every module that declares it: an owner decision, made here.
    expect($core)->toBe(['people', 'school']);
});

it('lets no module write another module\'s models; reading is all the core tier gives', function (): void {
    expect(ArchitectureRules::crossModuleWrites(realModules()))->toBe([]);
});

it('reports writes to another module\'s model, declared core or not, except from a factory', function (): void {
    foreach ([fixtureModules(), withTiers(withDependencies(fixtureModules(), [1 => ['good']]), [0 => 'core'])] as $modules) {
        $problems = ArchitectureRules::crossModuleWrites($modules);

        expect($problems)->toHaveCount(3);
        expect($problems[0])->toContain('Bad/Actions/ReachesIntoGood.php:20')->toContain('Thing::create()');
        expect($problems[1])->toContain('Bad/Actions/ReachesIntoGood.php:21')->toContain('->create()');
        expect($problems[2])->toContain('Bad/Actions/ReachesIntoGood.php:22')->toContain('->update()');
        // The read on line 25 and the factory's create are not reported.
        expect(str_contains(implode("\n", $problems), ':25'))->toBeFalse()
            ->and(str_contains(implode("\n", $problems), 'Factories'))->toBeFalse();
    }
});

it('still refuses a feature module\'s models, even when declared', function (): void {
    $modules = withTiers(withDependencies(fixtureModules(), [1 => ['good']]), [0 => 'feature']);

    // A factory may name the declared module's factory, not its model; and no other file may name the factory.
    $findings = fixtureFindings(ArchitectureRules::moduleImports($modules));
    expect($findings)->toContain('Database/Factories/BadThingFactory.php uses Models\\Thing', 'Support/NamesGoodFactory.php uses Database\\Factories\\ThingFactory');
    expect(in_array('Database/Factories/BadThingFactory.php uses Database\\Factories\\ThingFactory', $findings, true))->toBeFalse();
    expect(implode("\n", ArchitectureRules::moduleImports($modules)))->toContain('not under Contracts\\ or Events\\')
        ->and(ArchitectureRules::modelsStayInModule($modules))->toHaveCount(1);
});

it('still refuses a core module\'s models when the dependency is not declared', function (): void {
    $modules = withTiers(fixtureModules(), [0 => 'core']);

    expect(implode("\n", ArchitectureRules::moduleImports($modules)))->toContain('does not declare a dependency on [good]')
        ->and(ArchitectureRules::modelsStayInModule($modules))->toHaveCount(1);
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

// ARCHITECTURE 1.2 in screens and controllers: a declared core module's Models\ (and root enums) may be read, the
// same carve-out moduleImports gives. Nothing wider: not its Actions, not an undeclared core module, not a
// declared feature module's models.
it('lets Http and Livewire code read the models of a core module it declares, and nothing else of another module', function (): void {
    $modules = [
        ['key' => 'school', 'namespace' => 'App\Modules\School', 'directory' => 'app/Modules/School', 'dependsOn' => [], 'tier' => 'core'],
        ['key' => 'people', 'namespace' => 'App\Modules\People', 'directory' => 'app/Modules/People', 'dependsOn' => ['school'], 'tier' => 'core'],
        ['key' => 'fees', 'namespace' => 'App\Modules\Fees', 'directory' => 'app/Modules/Fees', 'dependsOn' => ['people'], 'tier' => 'feature'],
        ['key' => 'library', 'namespace' => 'App\Modules\Library', 'directory' => 'app/Modules/Library', 'dependsOn' => [], 'tier' => 'feature'],
    ];
    $file = fn (string $module, string $use): SourceFile => SourceFile::snippet(
        "app/Modules/{$module}/Livewire/Screen.php",
        "namespace App\\Modules\\{$module}\\Livewire; use {$use}; class Screen { function f() { return X::class; } }",
    );
    $problems = fn (string $module, string $use): array => ArchitectureRules::thinEntryPoints([$file($module, $use)], $modules);

    // Allowed: a declared core module's model and root enum.
    expect($problems('People', 'App\Modules\School\Models\Section as X'))->toBe([])
        ->and($problems('People', 'App\Modules\School\AcademicYearStatus as X'))->toBe([])
        ->and($problems('Fees', 'App\Modules\People\Models\Student as X'))->toBe([]);

    // Refused: the core module's Actions, a core module not declared, a declared feature module's models.
    expect(implode("\n", $problems('People', 'App\Modules\School\Actions\SaveClass as X')))->toContain('from module [school]')
        ->and(implode("\n", $problems('Fees', 'App\Modules\School\Models\Section as X')))->toContain('from module [school]')
        ->and(implode("\n", $problems('Library', 'App\Modules\People\Models\Student as X')))->toContain('from module [people]')
        ->and(implode("\n", $problems('Library', 'App\Modules\Fees\Models\Fee as X')))->toContain('from module [fees]');

    // A Platform screen reads no module at all, core or not.
    $platform = SourceFile::snippet('app/Platform/Ui/Livewire/Home.php', 'namespace App\Platform\Ui\Livewire; use App\Modules\School\Models\Section; class Home { function f() { return Section::class; } }');
    expect(ArchitectureRules::thinEntryPoints([$platform], $modules))->toHaveCount(1);
});

it('keeps Eloquent relations inside one module', function (): void {
    expect(ArchitectureRules::modelsStayInModule(realModules()))->toBe([]);
});

it('catches a model that reaches into another module, even one it depends on', function (): void {
    $problems = ArchitectureRules::modelsStayInModule(withDependencies(fixtureModules(), [1 => ['good']]));

    expect($problems)->toHaveCount(1);
    expect($problems[0])->toContain('Models/BadThing.php')->toContain('model in [bad] uses [Tests\\Fixtures\\Modules\\Good\\Models\\Thing] from [good]');
});

// --- Livewire rules ------------------------------------------------------------------------

/**
 * Every directory of Blade views: resources/views, the kit's and every Platform or module Resources/views.
 *
 * @return list<string>
 */
function viewDirectories(): array
{
    $platform = glob(app_path('Platform/*/Resources/views')) ?: [];
    $modules = glob(app_path('Modules/*/Resources/views')) ?: [];

    return [resource_path('views'), ...$platform, ...$modules];
}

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

it('requires #[Locked] on every form of id property: id, *Id, *_id, id lists and promoted ones', function (): void {
    $code = 'namespace App\Livewire; use Livewire\Attributes\Locked; class C extends \Livewire\Component {
        public string $id = "";
        public string $studentId = "";
        public string $student_id = "";
        public array $studentIds = [];
        public array $student_ids = [];
        #[Locked] public string $lockedId = "";
        #[Locked] public array $lockedIds = [];
        public string $identity = "";
        public string $paid = "";
        protected string $hiddenId = "";
        public function __construct(public string $promotedId, readonly string $readonlyId, #[Locked] public string $lockedPromotedId, private string $privateId, string $plainId) {}
    }';

    $names = array_map(
        fn (string $problem): string => (string) preg_replace('/^.*\$(\w+) .*$/', '$1', $problem),
        ArchitectureRules::livewireUnlockedIds(SourceFile::snippet('app/Livewire/C.php', $code)),
    );

    expect($names)->toBe(['id', 'studentId', 'student_id', 'studentIds', 'student_ids', 'promotedId', 'readonlyId']);
});

it('has no single-file or multi-file Livewire component: class components only', function (): void {
    // LivewireWalker only sees classes, so a component written into a Blade file would dodge every Livewire rule.
    expect(config('livewire.make_command.type'))->toBe('class');
    expect(viewDirectories())->toContain(app_path('Platform/Ui/Resources/views'));
    expect(ArchitectureRules::nonClassLivewireComponents(viewDirectories()))->toBe([]);
});

it('applies the Livewire rules to the kit traits that components use', function (): void {
    $traits = array_values(array_filter(
        SourceFile::cached(['app/Platform/Ui']),
        fn (SourceFile $file): bool => str_contains($file->path, '/Table/') || str_contains($file->path, '/Forms/'),
    ));

    expect(array_map(fn (SourceFile $file): string => $file->path, $traits))->toContain('app/Platform/Ui/Table/WithDataTable.php');
    expect(array_merge([], ...array_map(ArchitectureRules::livewireWrites(...), $traits)))->toBe([]);
    expect(array_merge([], ...array_map(ArchitectureRules::livewireUnlockedIds(...), $traits)))->toBe([]);
});

it('catches single-file and multi-file Livewire components', function (): void {
    $directory = sys_get_temp_dir().'/sms-livewire-sfc-'.bin2hex(random_bytes(4));
    mkdir($directory.'/components/counter', 0777, true);
    mkdir($directory.'/mail', 0777, true);
    file_put_contents($directory.'/components/⚡profile.blade.php', '<div></div>');
    file_put_contents($directory.'/components/form.blade.php', "<?php\nuse Livewire\\Component;\nnew class extends Component { public string \$studentId = ''; };\n?>\n<div></div>");
    file_put_contents($directory.'/components/counter/counter.php', "<?php\nnew class extends \\Livewire\\Component {};");
    file_put_contents($directory.'/components/counter/counter.blade.php', '<div></div>');
    // An attribute or a modifier between `new` and `class` is still an anonymous component.
    file_put_contents($directory.'/components/titled.blade.php', "<?php\nnew #[\\Livewire\\Attributes\\Title('x')] class extends \\Livewire\\Component {};\n?>\n<div></div>");
    file_put_contents($directory.'/components/frozen.blade.php', "<?php\nuse Livewire\\Component;\nnew readonly class extends Component {};\n?>\n<div></div>");
    file_put_contents($directory.'/components/volt.blade.php', "<?php\nuse Livewire\\Volt\\Component;\nnew class extends Component {};\n?>\n<div></div>");
    // A Blade layout directive is not a class.
    file_put_contents($directory.'/mail/page.blade.php', "@extends('layouts.app')\n@section('content') <x-component /> @endsection");
    file_put_contents($directory.'/mail/plain.blade.php', '{{ $code }}');
    file_put_contents($directory.'/components/button.blade.php', '@props(["label"]) <button>{{ $label }}</button>');

    try {
        $problems = implode("\n", ArchitectureRules::nonClassLivewireComponents([$directory]));
    } finally {
        exec('rm -rf '.escapeshellarg($directory));
    }

    expect($problems)->toContain('⚡profile.blade.php')->toContain('form.blade.php')->toContain('counter/counter.php')
        ->toContain('titled.blade.php')->toContain('frozen.blade.php')->toContain('volt.blade.php');
    foreach (['plain.blade.php', 'button.blade.php', 'counter.blade.php', 'page.blade.php'] as $innocent) {
        expect($problems)->not->toContain($innocent);
    }
});

it('catches the fixture component that saves a model and the one with an unlocked id', function (): void {
    Fixtures::enable();

    $components = LivewireWalker::components(Fixtures::livewireRoots());
    expect($components)->toBe([FixtureExportTable::class, FixtureForm::class, FixtureMoneyForm::class, FixtureTable::class, FixtureUploadForm::class, SavesModelDirectly::class, UnlockedId::class]);

    $sources = array_combine($components, livewireSources(Fixtures::livewireRoots()));
    $load = fn (string $class): SourceFile => $sources[$class];

    // The kit fixtures are the clean controls: they write through Actions and hold no unlocked id.
    foreach ([FixtureExportTable::class, FixtureForm::class, FixtureMoneyForm::class, FixtureTable::class, FixtureUploadForm::class] as $clean) {
        expect(ArchitectureRules::livewireWrites($load($clean)))->toBe([])
            ->and(ArchitectureRules::livewireUnlockedIds($load($clean)))->toBe([]);
    }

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

it('catches every DB facade method in a module except transaction and afterCommit', function (string $call): void {
    $file = fn (string $use, string $body): SourceFile => SourceFile::snippet('app/Modules/Fees/Actions/A.php', "namespace App\\Modules\\Fees\\Actions; {$use} class A { function f() { {$body}; } }");

    // Through the imported facade, and through the global \DB alias.
    expect(ArchitectureRules::rawDatabaseAccess([$file('use Illuminate\Support\Facades\DB;', "DB::{$call}")]))->toHaveCount(1);
    expect(ArchitectureRules::rawDatabaseAccess([$file('', "\\DB::{$call}")]))->toHaveCount(1);
})->with([
    'select("select 1")', 'selectOne("select 1")', 'scalar("select 1")', 'insert("insert into x values (1)")',
    'update("update x set a = 1")', 'delete("delete from x")', 'affectingStatement("delete from x")',
    'unprepared("drop table x")', 'statement("y")', 'table("x")', 'connection()', 'connection("pgsql_owner")',
    'raw("now()")', 'cursor("select 1")',
]);

it('lets a module open a transaction and register an after-commit callback', function (): void {
    $code = 'namespace App\Modules\Fees\Actions; use Illuminate\Support\Facades\DB; class A { function f() { DB::transaction(fn () => 1); DB::afterCommit(fn () => 1); } }';

    expect(ArchitectureRules::rawDatabaseAccess([SourceFile::snippet('app/Modules/Fees/Actions/A.php', $code)]))->toBe([]);
});

// --- Writes that skip model events (audit, login reconciliation) -----------------------------

it('makes no query-builder write to a model in a module outside Queries', function (): void {
    expect(SourceFile::cached(['app/Modules']))->not->toBeEmpty();
    expect(ArchitectureRules::queryWrites(SourceFile::cached(['app/Modules'])))->toBe([]);
});

it('catches a write that goes round the model, however the query is reached', function (string $statement): void {
    $file = fn (string $path): SourceFile => SourceFile::snippet($path, "namespace App\\Modules\\People\\Actions; use App\\Modules\\People\\Models\\Student; class A { function f(\$staff, \$ids) { {$statement}; } }");

    expect(ArchitectureRules::queryWrites([$file('app/Modules/People/Actions/A.php')]))->toHaveCount(1);
    // Queries directories and Platform are where such writes may live.
    expect(ArchitectureRules::queryWrites([$file('app/Modules/People/Queries/A.php'), $file('app/Platform/Identity/A.php')]))->toBe([]);
})->with([
    'Student::query()->update(["status" => "left"])',
    'Student::query()->where("a", 1)->delete()',
    'Student::where("a", 1)->update([])',
    'Student::whereIn("id", $ids)->delete()',
    'Student::query()->insert([])',
    'Student::query()->upsert([], ["id"])',
    'Student::query()->insertOrIgnore([])',
    'Student::query()->where("a", 1)->increment("n")',
    'Student::query()->where("a", 1)->decrement("n")',
    'Student::query()->truncate()',
    'Student::insert([])',
    'Student::upsert([], ["id"])',
    'Student::insertOrIgnore([])',
    'Student::truncate()',
    '$staff->roles()->delete()',
    '$staff->roles()->where("role", "x")->update([])',
    '$staff->newQuery()->whereKey(1)->update([])',
    '$this->students()->increment("n")',
]);

it('lets a module write through a loaded model', function (): void {
    $code = 'namespace App\Modules\People\Actions; use App\Modules\People\Models\Student; use Illuminate\Support\Facades\Storage; class A { function f($staff, $role) {
        $role->delete(); $staff->update(["name" => "x"]); $staff->save(); $this->staff->delete(); $staff->increment("n");
        $staff->roles()->whereNotIn("role", [])->get()->each(fn ($role) => $role->delete());
        Student::query()->firstOrCreate(["a" => 1]); Student::create([]); $staff->roles()->create([]);
        Storage::disk("local")->delete("a.txt"); parent::delete();
    } }';

    expect(ArchitectureRules::queryWrites([SourceFile::snippet('app/Modules/People/Actions/A.php', $code)]))->toBe([]);
});

it('uses one database connection: no model declares $connection and nothing names a connection', function (): void {
    expect(ArchitectureRules::namedConnections(appFiles()))->toBe([]);
});

it('catches a model with its own connection and a named DB::connection call', function (): void {
    $problems = implode("\n", ArchitectureRules::namedConnections([
        SourceFile::snippet('app/Modules/Fees/Models/Fee.php', 'namespace App\Modules\Fees\Models; class Fee extends \Illuminate\Database\Eloquent\Model { protected $connection = "reports"; }'),
        SourceFile::snippet('app/Platform/Reports/R.php', 'namespace App\Platform\Reports; use Illuminate\Support\Facades\DB; class R { function f() { DB::connection("pgsql_owner")->select("x"); DB::connection()->select("y"); } }'),
    ]));

    expect($problems)->toContain('Fee.php')->toContain('declares $connection')->toContain('R.php:1 names a database connection');
    expect(substr_count($problems, "\n"))->toBe(1);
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

it('makes every job constructor call parent::__construct()', function (): void {
    // SchoolJob captures the school there and both set afterCommit; a constructor that skips it dispatches a
    // job with no school, or one that survives a rollback.
    expect(ArchitectureRules::jobConstructors(ClassFinder::classes(['app' => 'App\\'])))->toBe([]);
});

it('catches a job whose constructor skips the parent', function (): void {
    $problems = ArchitectureRules::jobConstructors([SkipsParentConstructor::class, RecordsSchoolJob::class, TouchesTenantPlatformJob::class]);

    expect($problems)->toHaveCount(1);
    expect($problems[0])->toContain(SkipsParentConstructor::class);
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
    // The global alias and the helper are the same cache.
    expect(ArchitectureRules::cacheFacadeInModules([SourceFile::snippet('app/Modules/Fees/B.php', 'namespace App\Modules\Fees; class B { function f() { \Cache::get("x"); } }')]))->toHaveCount(1);
    expect(ArchitectureRules::cacheFacadeInModules([SourceFile::snippet('app/Modules/Fees/C.php', 'namespace App\Modules\Fees; class C { function f() { return cache("x"); } }')]))->toHaveCount(1);
    expect(ArchitectureRules::cacheFacadeInModules([SourceFile::snippet('app/Modules/Fees/D.php', 'namespace App\Modules\Fees; class D { function f() { return cache()->get("x"); } }')]))->toHaveCount(1);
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

it('catches a date string taken from now() however the chain is written', function (string $expression): void {
    $code = "namespace App; use Illuminate\\Support\\Carbon; class A { function f(\$tz) { return {$expression}; } }";

    expect(ArchitectureRules::clockCalls([SourceFile::snippet('app/Modules/Fees/A.php', $code)]))->toHaveCount(1);
})->with([
    'now($tz)->toDateString()',
    'now()->setTimezone($tz)->toDateString()',
    'now("Asia/Thimphu")->startOfDay()->toDateString()',
    'Carbon::now($tz)->toDateString()',
]);

it('still lets code format a timestamp or a stored date', function (): void {
    // format() is left alone: the platform's UTC-day counters (OtpLimiter) legitimately format now('UTC').
    $code = 'namespace App; class A { function f($m) { return [now("UTC")->format("Y-m-d H:i"), now("UTC")->format("Y-m-d"), $m->joined_on->toDateString(), $m->joined_on->format("Y-m-d"), now()->toDateTimeString()]; } }';

    expect(ArchitectureRules::clockCalls([SourceFile::snippet('app/Modules/Fees/A.php', $code)]))->toBe([]);
});

// --- Identity and owner internals ----------------------------------------------------------

/**
 * The identity-rule findings for the app that mention any of the given words.
 *
 * @param  list<string>  $words
 * @return list<string>
 */
function identityProblemsAbout(array $words): array
{
    return array_values(array_filter(
        ArchitectureRules::identityAccess(appFiles()),
        fn (string $problem): bool => array_any($words, fn (string $word): bool => str_contains($problem, $word)),
    ));
}

it('keeps Modules away from UserIdentifier, SchoolLogin, ContactDirectory and the identity_* function names', function (): void {
    expect(ArchitectureRules::identityAccess(SourceFile::cached(['app/Modules'])))->toBe([]);
});

it('lets only Platform\\Identity reference UserIdentifier and the identity_* function names', function (): void {
    expect(identityProblemsAbout(['UserIdentifier', 'LoginCode', 'identity_*', 'user_identifiers', 'login_codes']))->toBe([]);
});

it('lets only Platform\\Identity and Platform\\Authorization reference SchoolLogin', function (): void {
    expect(identityProblemsAbout(['SchoolLogin', 'school_logins']))->toBe([]);
});

it('lets only Platform\\Owner reference owner_usage_counts and support_grants_active', function (): void {
    expect(identityProblemsAbout(['owner_usage_counts', 'support_grants_active']))->toBe([]);
});

it('keeps the school setting in Platform\\Tenancy and Platform\\Database', function (): void {
    expect(identityProblemsAbout(['app.school_id', 'set_config']))->toBe([]);
    // Nothing else is left over: the four filters above cover every finding the rule can make.
    expect(ArchitectureRules::identityAccess(appFiles()))->toBe([]);
});

it('catches the global identity tables, LoginCode and the school setting used in the wrong place', function (): void {
    $problems = implode("\n", ArchitectureRules::identityAccess([
        SourceFile::snippet('app/Modules/People/A.php', 'namespace App\Modules\People; use App\Platform\Identity\Models\LoginCode; class A { const Q = "select value from user_identifiers"; const R = "delete from login_codes"; }'),
        SourceFile::snippet('app/Modules/People/B.php', 'namespace App\Modules\People; class B { const Q = "select set_config(\'app.school_id\', ?, false)"; }'),
        SourceFile::snippet('app/Platform/Http/C.php', 'namespace App\Platform\Http; use App\Platform\Identity\Models\LoginCode; class C { const Q = "select current_setting(\'app.school_id\')"; }'),
        SourceFile::snippet('app/Platform/Identity/Ok.php', 'namespace App\Platform\Identity; use App\Platform\Identity\Models\LoginCode; class Ok { const Q = "select * from user_identifiers join login_codes on true"; }'),
        SourceFile::snippet('app/Platform/Tenancy/Ok.php', 'namespace App\Platform\Tenancy; class Ok { const Q = "select set_config(\'app.school_id\', ?, false)"; }'),
        SourceFile::snippet('database/migrations/2026_01_01_000000_ok.php', 'return new class { const T = "user_identifiers"; const U = "login_codes"; };'),
    ]));

    expect($problems)
        ->toContain('app/Modules/People/A.php:1 module code uses LoginCode')
        ->toContain('app/Modules/People/A.php names the user_identifiers table')
        ->toContain('app/Modules/People/A.php names the login_codes table')
        ->toContain('app/Modules/People/B.php touches the app.school_id setting')
        ->toContain('app/Platform/Http/C.php:1 only Platform\\Identity may use LoginCode')
        ->toContain('app/Platform/Http/C.php touches the app.school_id setting');
    expect($problems)->not->toContain('Ok.php');
    expect($problems)->not->toContain('_ok.php');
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
        // The global-table list may name the identity tables, but school_logins is a tenant table on no list.
        SourceFile::snippet('app/Platform/Database/GlobalTables.php', 'namespace App\Platform\Database; class GlobalTables { const ALL = ["user_identifiers", "school_logins"]; }'),
    ]));

    expect($problems)
        ->toContain('app/Modules/People/Q.php names the school_logins table')
        ->toContain('app/Platform/Tenancy/R.php names the school_logins table')
        ->toContain('app/Platform/Database/GlobalTables.php names the school_logins table');
    expect($problems)->not->toContain('GlobalTables.php names the user_identifiers table');
    expect($problems)->not->toContain('Ok.php');
    expect($problems)->not->toContain('Migrations');
});

it('lets only the Ledger module reference Journal and JournalLine', function (): void {
    expect(ArchitectureRules::journalAccess(appFiles()))->toBe([]);

    $caught = ArchitectureRules::journalAccess([
        SourceFile::snippet('app/Modules/Fees/Actions/A.php', 'namespace App\Modules\Fees\Actions; use App\Modules\Ledger\Models\Journal; class A { function f() { return Journal::query()->count(); } }'),
        SourceFile::snippet('app/Modules/Fees/Queries/B.php', 'namespace App\Modules\Fees\Queries; class B { function f() { return \App\Modules\Ledger\Models\JournalLine::query()->count(); } }'),
        // Round the models, by the tables' names: the same reach.
        SourceFile::snippet('app/Modules/Fees/Queries/C.php', 'namespace App\Modules\Fees\Queries; use Illuminate\Support\Facades\DB; class C { const Q = "select sum(debit_amount) from journal_lines"; function f() { return DB::table("journals")->count(); } }'),
        SourceFile::snippet('app/Platform/Reporting/D.php', 'namespace App\Platform\Reporting; class D { const Q = "select * from journals j join x on true"; }'),
        SourceFile::snippet('app/Modules/Ledger/Posting/Ok.php', 'namespace App\Modules\Ledger\Posting; use App\Modules\Ledger\Models\Journal; class Ok { const Q = "select * from journal_lines"; function f() { return Journal::query()->count(); } }'),
        // Another class of the same short name, and the word in text, are not the ledger's journals.
        SourceFile::snippet('app/Modules/Fees/Ok.php', 'namespace App\Modules\Fees; use App\Modules\Fees\Models\Journal; class Ok { const T = "the journals of the year"; function f(Journal $j, string $journal_id) {} }'),
    ]);

    expect($caught)->toBe([
        'app/Modules/Fees/Actions/A.php:1 only Modules\Ledger may use Journal',
        'app/Modules/Fees/Queries/B.php:1 only Modules\Ledger may use JournalLine',
        'app/Modules/Fees/Queries/C.php names the journal_lines table; only Modules\Ledger may',
        'app/Modules/Fees/Queries/C.php names the journals table; only Modules\Ledger may',
        'app/Platform/Reporting/D.php names the journals table; only Modules\Ledger may',
    ]);
});

it('lets only LeaveLedgerWriter write the leave ledger', function (): void {
    expect(ArchitectureRules::leaveLedgerWriters(appFiles()))->toBe([]);

    $line = 'use App\Modules\Leave\Models\LeaveLedgerLine;';
    $caught = ArchitectureRules::leaveLedgerWriters([
        SourceFile::snippet('app/Modules/Leave/Actions/A.php', 'namespace App\Modules\Leave\Actions; '.$line.' class A { function f() { return LeaveLedgerLine::create([]); } }'),
        SourceFile::snippet('app/Modules/Leave/Actions/B.php', 'namespace App\Modules\Leave\Actions; '.$line.' class B { function f() { $l = new LeaveLedgerLine; $l->save(); } }'),
        SourceFile::snippet('app/Modules/Leave/Queries/C.php', 'namespace App\Modules\Leave\Queries; '.$line.' class C { function f() { LeaveLedgerLine::query()->insertOrIgnore([]); } }'),
        SourceFile::snippet('app/Modules/Leave/Queries/D.php', 'namespace App\Modules\Leave\Queries; use Illuminate\Support\Facades\DB; class D { function f() { DB::table("leave_ledger")->insert([]); } }'),
        SourceFile::snippet('app/Platform/Reporting/E.php', 'namespace App\Platform\Reporting; class E { const Q = "insert into leave_ledger (id) values (?)"; }'),
        SourceFile::snippet('app/Modules/Leave/Support/F.php', 'namespace App\Modules\Leave\Support; class F { function f() { \App\Modules\Leave\Models\LeaveLedgerLine::forceCreate([]); } }'),
        // Reading is not writing; the writer and a migration may write and name it.
        SourceFile::snippet('app/Modules/Leave/Queries/Ok.php', 'namespace App\Modules\Leave\Queries; '.$line.' use Illuminate\Support\Facades\DB; class Ok { function f() { DB::table("leave_ledger")->sum("days"); return LeaveLedgerLine::query()->where("kind", "grant")->sum("days"); } }'),
        SourceFile::snippet(ArchitectureRules::LEAVE_LEDGER_WRITER, 'namespace App\Modules\Leave\Ledger; '.$line.' class LeaveLedgerWriter { function f() { return LeaveLedgerLine::query()->create([]); } }'),
        SourceFile::snippet('app/Modules/Leave/Database/Migrations/2027_01_12_000014_x.php', 'return new class { const Q = "insert into leave_ledger (id) values (1)"; };'),
    ]);

    expect($caught)->toBe([
        'app/Modules/Leave/Actions/A.php:1 writes with LeaveLedgerLine::create(); only LeaveLedgerWriter writes the leave ledger',
        'app/Modules/Leave/Actions/B.php:1 makes a new LeaveLedgerLine; only LeaveLedgerWriter writes the leave ledger',
        'app/Modules/Leave/Queries/C.php:1 writes the leave ledger with ->insertOrIgnore(); only LeaveLedgerWriter writes it',
        'app/Modules/Leave/Queries/D.php:1 writes the leave ledger with ->insert(); only LeaveLedgerWriter writes it',
        'app/Platform/Reporting/E.php inserts into leave_ledger by name; only LeaveLedgerWriter writes the leave ledger',
        'app/Modules/Leave/Support/F.php:1 writes with LeaveLedgerLine::forceCreate(); only LeaveLedgerWriter writes the leave ledger',
    ]);
});

it('resets a module\'s setup only from a console command', function (): void {
    expect(ArchitectureRules::resetCallers(appFiles()))->toBe([]);

    $caught = ArchitectureRules::resetCallers([
        // The console commands may, and the reset Action may use the two Platform pieces.
        SourceFile::snippet('app/Modules/Ledger/Console/ResetBooksSetupCommand.php', 'namespace App\Modules\Ledger\Console; use App\Modules\Ledger\Actions\ResetBooksSetup; class C { function f(ResetBooksSetup $r) { $r->handle("x"); } }'),
        SourceFile::snippet('app/Modules/Ledger/Actions/ResetBooksSetup.php', 'namespace App\Modules\Ledger\Actions; class ResetBooksSetup { function f($s, $m) { $s->clearForReset("k"); $m->forgetAtReset("ledger"); } }'),
        // Anywhere else is refused: a screen, a controller, another Action, a job.
        SourceFile::snippet('app/Modules/Ledger/Livewire/BooksSetup.php', 'namespace App\Modules\Ledger\Livewire; use App\Modules\Ledger\Actions\ResetBooksSetup; class B { function f() { app(ResetBooksSetup::class)->handle("x"); } }'),
        SourceFile::snippet('app/Platform/Settings/Http/Reset.php', 'namespace App\Platform\Settings\Http; class R { function f($s) { $s->clearForReset("k"); } }'),
        SourceFile::snippet('app/Modules/Fees/Actions/StopFees.php', 'namespace App\Modules\Fees\Actions; class S { function f($m) { $m->forgetAtReset("fees"); } }'),
        SourceFile::snippet('app/Modules/Ledger/Jobs/Tidy.php', 'namespace App\Modules\Ledger\Jobs; class T { function f() { return \App\Modules\Ledger\Actions\ResetBooksSetup::class; } }'),
    ]);

    expect($caught)->toBe([
        'app/Modules/Ledger/Livewire/BooksSetup.php:1 uses App\Modules\Ledger\Actions\ResetBooksSetup; only a console command may reset a setup',
        'app/Platform/Settings/Http/Reset.php:1 calls clearForReset(); only a console command or a reset Action may',
        'app/Modules/Fees/Actions/StopFees.php:1 calls forgetAtReset(); only a console command or a reset Action may',
        'app/Modules/Ledger/Jobs/Tidy.php:1 uses App\Modules\Ledger\Actions\ResetBooksSetup; only a console command may reset a setup',
    ]);
});

it('calls the Poster from Actions only, never from Http, Livewire, a listener or anywhere else', function (): void {
    expect(ArchitectureRules::posterCallers(appFiles()))->toBe([]);

    $use = 'use App\Modules\Ledger\Contracts\Poster; class X { function __construct(private Poster $poster) {} }';
    $caught = ArchitectureRules::posterCallers([
        SourceFile::snippet('app/Modules/Fees/Livewire/RecordPayment.php', 'namespace App\Modules\Fees\Livewire; '.$use),
        SourceFile::snippet('app/Modules/Fees/Http/Api/V1/PaymentController.php', 'namespace App\Modules\Fees\Http\Api\V1; '.$use),
        SourceFile::snippet('app/Modules/Fees/Listeners/PostCharge.php', 'namespace App\Modules\Fees\Listeners; '.$use),
        SourceFile::snippet('app/Modules/Fees/Support/ChargeListener.php', 'namespace App\Modules\Fees\Support; class ChargeListener { function f(\App\Modules\Ledger\Posting\LedgerPoster $p) {} }'),
        // A provider, and any file that registers a listener, are listeners' places too.
        SourceFile::snippet('app/Providers/AppServiceProvider.php', 'namespace App\Providers; '.$use),
        SourceFile::snippet('app/Modules/Fees/FeesServiceProvider.php', 'namespace App\Modules\Fees; use Illuminate\Support\Facades\Event; class P { function boot() { Event::listen("x", fn (\App\Modules\Ledger\Contracts\Poster $p) => $p); } }'),
        // Any module's provider, though it registers no listener; the Ledger's own binds the contract and may.
        SourceFile::snippet('app/Modules/Payables/PayablesServiceProvider.php', 'namespace App\Modules\Payables; '.$use),
        SourceFile::snippet('app/Modules/Ledger/LedgerServiceProvider.php', 'namespace App\Modules\Ledger; '.$use),
        // Every way of registering a listener: a subscriber, the dispatcher in a variable, or from the container.
        SourceFile::snippet('app/Modules/Fees/Support/Subscribe.php', 'namespace App\Modules\Fees\Support; use Illuminate\Support\Facades\Event; class S { function f() { Event::subscribe(Poster::class); } } use App\Modules\Ledger\Contracts\Poster;'),
        SourceFile::snippet('app/Modules/Fees/Support/Dispatcher.php', 'namespace App\Modules\Fees\Support; class D { function f($events) { $events->listen("x", fn (\App\Modules\Ledger\Contracts\Poster $p) => $p); } }'),
        SourceFile::snippet('app/Modules/Fees/Support/Container.php', 'namespace App\Modules\Fees\Support; class C { function f() { app("events")->listen("x", fn (\App\Modules\Ledger\Contracts\Poster $p) => $p); } }'),
        // An Action posts; the Ledger's Posting implements the contract.
        SourceFile::snippet('app/Modules/Fees/Actions/RecordPayment.php', 'namespace App\Modules\Fees\Actions; '.$use),
        SourceFile::snippet('app/Modules/Ledger/Posting/LedgerPoster.php', 'namespace App\Modules\Ledger\Posting; '.$use),
        // Anywhere else is outside an Action: a job, a support class, the Ledger's own support or a console command.
        SourceFile::snippet('app/Modules/Fees/Jobs/GenerateDuesJob.php', 'namespace App\Modules\Fees\Jobs; '.$use),
        SourceFile::snippet('app/Modules/Fees/Support/Charges.php', 'namespace App\Modules\Fees\Support; '.$use),
        SourceFile::snippet('app/Modules/Ledger/Support/Helper.php', 'namespace App\Modules\Ledger\Support; '.$use),
        SourceFile::snippet('app/Modules/Fees/Console/Post.php', 'namespace App\Modules\Fees\Console; '.$use),
        // An Action that registers a listener is a listener's place.
        SourceFile::snippet('app/Modules/Fees/Actions/Listens.php', 'namespace App\Modules\Fees\Actions; use Illuminate\Support\Facades\Event; class L { function f() { Event::listen("x", fn (\App\Modules\Ledger\Contracts\Poster $p) => $p); } }'),
    ]);

    expect($caught)->toBe([
        'app/Modules/Fees/Livewire/RecordPayment.php:1 calls the Poster from Livewire; post from an Action',
        'app/Modules/Fees/Http/Api/V1/PaymentController.php:1 calls the Poster from Http; post from an Action',
        'app/Modules/Fees/Listeners/PostCharge.php:1 calls the Poster from a listener; post from an Action',
        'app/Modules/Fees/Support/ChargeListener.php:1 calls the Poster from a listener; post from an Action',
        'app/Providers/AppServiceProvider.php:1 calls the Poster from a provider; post from an Action',
        'app/Modules/Fees/FeesServiceProvider.php:1 calls the Poster from a listener; post from an Action',
        'app/Modules/Payables/PayablesServiceProvider.php:1 calls the Poster from a provider; post from an Action',
        'app/Modules/Fees/Support/Subscribe.php:1 calls the Poster from a listener; post from an Action',
        'app/Modules/Fees/Support/Dispatcher.php:1 calls the Poster from a listener; post from an Action',
        'app/Modules/Fees/Support/Container.php:1 calls the Poster from a listener; post from an Action',
        'app/Modules/Fees/Jobs/GenerateDuesJob.php:1 calls the Poster from outside an Action; post from an Action',
        'app/Modules/Fees/Support/Charges.php:1 calls the Poster from outside an Action; post from an Action',
        'app/Modules/Ledger/Support/Helper.php:1 calls the Poster from outside an Action; post from an Action',
        'app/Modules/Fees/Console/Post.php:1 calls the Poster from outside an Action; post from an Action',
        'app/Modules/Fees/Actions/Listens.php:1 calls the Poster from a listener; post from an Action',
    ]);
});

it('uses SmsSender only in Platform Notifications and Identity', function (): void {
    expect(ArchitectureRules::smsSenderUse(appFiles()))->toBe([]);

    $problems = ArchitectureRules::smsSenderUse([
        SourceFile::snippet('app/Modules/People/A.php', 'namespace App\Modules\People; use App\Platform\Identity\Sms\SmsSender; class A { function f(SmsSender $s) {} }'),
        SourceFile::snippet('app/Platform/Settings/B.php', 'namespace App\Platform\Settings; class B { function f() { return app(\App\Platform\Identity\Sms\SmsSender::class); } }'),
        // Any part of the gateway, not only the interface: a driver built directly skips the meter too.
        SourceFile::snippet('app/Platform/Settings/C.php', 'namespace App\Platform\Settings; use App\Platform\Identity\Sms\LogSmsSender; class C { function f() { return new LogSmsSender; } }'),
        SourceFile::snippet('app/Platform/Notifications/Ok.php', 'namespace App\Platform\Notifications; use App\Platform\Identity\Sms\SmsSender; class Ok { function f(SmsSender $s) {} }'),
        SourceFile::snippet('app/Platform/Identity/Ok.php', 'namespace App\Platform\Identity; use App\Platform\Identity\Sms\SmsSender; class Ok { function f(SmsSender $s) {} }'),
    ]);

    expect(implode("\n", $problems))->toContain('app/Modules/People/A.php:1 uses App\Platform\Identity\Sms\SmsSender', 'app/Platform/Settings/B.php:1 uses App\Platform\Identity\Sms\SmsSender', 'app/Platform/Settings/C.php:1 uses App\Platform\Identity\Sms\LogSmsSender')
        ->and(implode("\n", $problems))->not->toContain('Ok.php');
});

it('People never imports Fees', function (): void {
    expect(ArchitectureRules::coreImportsFeature(SourceFile::cached(['app/Modules/People']), 'Fees'))->toBe([]);
});

it('catches People reaching into Fees, by import or by a class name in a string (canary)', function (): void {
    expect(ArchitectureRules::coreImportsFeature([
        SourceFile::snippet('app/Modules/People/Actions/X.php', 'namespace App\Modules\People\Actions; use App\Modules\Fees\Models\FeeCharge; class X { function f() { return app(\'App\\Modules\\Fees\\People\\FeesEnrolmentChangeGate\'); } }'),
        SourceFile::snippet('app/Modules/People/Actions/Y.php', 'namespace App\Modules\People\Actions; use App\Modules\People\Contracts\EnrolmentChangeGate; class Y {}'),
    ], 'Fees'))->toBe([
        'app/Modules/People/Actions/X.php:1 imports [App\Modules\Fees\Models\FeeCharge]',
        'app/Modules/People/Actions/X.php names [App\Modules\Fees\People\FeesEnrolmentChangeGate]',
    ]);
});

it('Payables reaches only Platform and the ledger\'s contracts', function (): void {
    // Its manifest declares the ledger alone, and nothing in it names another module but Ledger\Contracts.
    $payables = collect(ModuleRegistry::all())->firstOrFail(fn (ModuleManifest $manifest): bool => $manifest->key === 'payables');

    expect($payables->dependsOn)->toBe(['ledger'])
        ->and(ArchitectureRules::reachesOnlyLedgerContracts(SourceFile::cached(['app/Modules/Payables']), 'Payables'))->toBe([]);
});

it('catches Payables reaching past the ledger\'s contracts (canary)', function (): void {
    expect(ArchitectureRules::reachesOnlyLedgerContracts([
        SourceFile::snippet('app/Modules/Payables/Actions/X.php', 'namespace App\Modules\Payables\Actions; use App\Modules\Ledger\Models\LedgerAccount; use App\Modules\Ledger\Contracts\Poster; use App\Modules\Payables\Models\Supplier; class X { function f() { return app(\'App\\Modules\\Fees\\Models\\FeeHead\'); } }'),
        // The ledger's factory: a Payables factory may name it, nothing else of Payables may.
        SourceFile::snippet('app/Modules/Payables/Database/Factories/YFactory.php', 'namespace App\Modules\Payables\Database\Factories; use App\Modules\Ledger\Database\Factories\LedgerAccountFactory; class YFactory { function f() { return LedgerAccountFactory::new(); } }'),
        SourceFile::snippet('app/Modules/Payables/Actions/Z.php', 'namespace App\Modules\Payables\Actions; use App\Modules\Ledger\Database\Factories\LedgerAccountFactory; class Z { function f() { return LedgerAccountFactory::new(); } }'),
    ], 'Payables'))->toBe([
        'app/Modules/Payables/Actions/X.php:1 uses [App\Modules\Ledger\Models\LedgerAccount]',
        'app/Modules/Payables/Actions/X.php names [App\Modules\Fees\Models\FeeHead]',
        // Named twice on its line: imported, then called.
        'app/Modules/Payables/Actions/Z.php:1 uses [App\Modules\Ledger\Database\Factories\LedgerAccountFactory]',
        'app/Modules/Payables/Actions/Z.php:1 uses [App\Modules\Ledger\Database\Factories\LedgerAccountFactory]',
    ]);
});

it('Banking reaches only Platform and the ledger\'s contracts', function (): void {
    // Its manifest declares the ledger alone, and nothing in it names another module but Ledger\Contracts (never Payables).
    $banking = collect(ModuleRegistry::all())->firstOrFail(fn (ModuleManifest $manifest): bool => $manifest->key === 'banking');

    expect($banking->dependsOn)->toBe(['ledger'])
        ->and(ArchitectureRules::reachesOnlyLedgerContracts(SourceFile::cached(['app/Modules/Banking']), 'Banking'))->toBe([]);
});

it('catches Banking reaching past the ledger\'s contracts or into Payables (canary)', function (): void {
    expect(ArchitectureRules::reachesOnlyLedgerContracts([
        SourceFile::snippet('app/Modules/Banking/Actions/X.php', 'namespace App\Modules\Banking\Actions; use App\Modules\Ledger\Models\LedgerAccount; use App\Modules\Ledger\Contracts\Poster; use App\Modules\Banking\Models\MoneyTransfer; class X { function f() { return app(\'App\\Modules\\Payables\\Models\\PettyCashVoucher\'); } }'),
        // The ledger's factory: a Banking factory may name it, nothing else of Banking may.
        SourceFile::snippet('app/Modules/Banking/Database/Factories/YFactory.php', 'namespace App\Modules\Banking\Database\Factories; use App\Modules\Ledger\Database\Factories\LedgerAccountFactory; class YFactory { function f() { return LedgerAccountFactory::new(); } }'),
        SourceFile::snippet('app/Modules/Banking/Livewire/Z.php', 'namespace App\Modules\Banking\Livewire; use App\Modules\Payables\Livewire\PettyCash\Index; class Z {}'),
    ], 'Banking'))->toBe([
        'app/Modules/Banking/Actions/X.php:1 uses [App\Modules\Ledger\Models\LedgerAccount]',
        'app/Modules/Banking/Actions/X.php names [App\Modules\Payables\Models\PettyCashVoucher]',
        'app/Modules/Banking/Livewire/Z.php:1 uses [App\Modules\Payables\Livewire\PettyCash\Index]',
    ]);
});

it('lets the public website\'s controllers read only through PublicSite', function (): void {
    // The canary is in PublicSiteRoutesTest, beside the public routes' own rules; the rule runs on the real files here only.
    expect(ArchitectureRules::publicSiteReads(appFiles()))->toBe([]);
});

it('lets only Platform\Files\PublicImages name files.public_disk or the website disk', function (): void {
    expect(ArchitectureRules::publicDiskNames(SourceFile::cached(['app', 'routes', 'database', 'bootstrap'])))->toBe([])
        ->and((string) file_get_contents(SourceFile::root().'/'.ArchitectureRules::PUBLIC_IMAGES))->toContain("'files.public_disk'");

    // Canary: every way of naming the disk is caught, the module key `website` alone is not.
    $problems = ArchitectureRules::publicDiskNames([
        SourceFile::snippet('app/Modules/Website/A.php', 'namespace App\Modules\Website; class A { function f() { return config("files.public_disk"); } }'),
        SourceFile::snippet('app/Platform/Files/B.php', 'namespace App\Platform\Files; use Illuminate\Support\Facades\Storage; class B { function f() { Storage::disk(\'website\')->put("x", "y"); } }'),
        SourceFile::snippet('app/Platform/Files/C.php', 'namespace App\Platform\Files; class C { function f($m) { return $m->disk("website"); } }'),
        SourceFile::snippet('app/Modules/Website/D.php', 'namespace App\Modules\Website; class D { function f() { return [config("filesystems.disks.website.root"), public_path("website-media")]; } }'),
        SourceFile::snippet('app/Modules/Website/Ok.php', 'namespace App\Modules\Website; class Ok { function f($files) { return [$files->putImage($x, "website"), config("files.disk"), "website.manage"]; } }'),
        SourceFile::snippet(ArchitectureRules::PUBLIC_IMAGES, 'namespace App\Platform\Files; class PublicImages { function f() { return config("files.public_disk"); } }'),
    ]);

    expect($problems)->toBe([
        'app/Modules/Website/A.php names the public photo disk (files.public_disk); only PublicImages may',
        'app/Platform/Files/B.php:1 opens the website disk; only PublicImages may',
        'app/Platform/Files/C.php:1 opens the website disk; only PublicImages may',
        'app/Modules/Website/D.php names the public photo disk (filesystems.disks.website.root); only PublicImages may',
        'app/Modules/Website/D.php names the public photo disk (website-media); only PublicImages may',
    ]);
});

it('keeps files.disk and files.public_disk different', function (): void {
    // And FileStore never writes to the public disk: it cannot name it (the rule above), and it writes only to files.disk.
    $private = config()->string('files.disk');
    $public = config()->string('files.public_disk');

    expect($public)->not->toBe($private)
        ->and(config("filesystems.disks.{$public}"))->toBeArray()
        ->and(config("filesystems.disks.{$public}.visibility"))->toBe('public')
        ->and(config("filesystems.disks.{$private}.visibility"))->not->toBe('public');

    // Two local disks never share a folder, nor sit one inside the other.
    if (config("filesystems.disks.{$public}.driver") === 'local' && config("filesystems.disks.{$private}.driver") === 'local') {
        $publicRoot = rtrim(config()->string("filesystems.disks.{$public}.root"), '/').'/';
        $privateRoot = rtrim(config()->string("filesystems.disks.{$private}.root"), '/').'/';
        expect(str_starts_with($publicRoot, $privateRoot) || str_starts_with($privateRoot, $publicRoot))->toBeFalse();
    }

    $fileStore = (string) file_get_contents(SourceFile::root().'/app/Platform/Files/FileStore.php');
    expect($fileStore)->toContain("config()->string('files.disk')")
        ->and($fileStore)->not->toContain('PublicImages');
});

it('keeps Platform from importing anything in Modules', function (): void {
    expect(ArchitectureRules::platformImportsModules(SourceFile::cached(['app/Platform'])))->toBe([]);
});

it('catches Platform importing a module', function (): void {
    expect(ArchitectureRules::platformImportsModules([
        SourceFile::snippet('app/Platform/X.php', 'namespace App\Platform; use App\Modules\People\Models\Student; class X {}'),
    ]))->toHaveCount(1);
});

// --- Money -----------------------------------------------------------------------------------

it('bans float in the money namespaces', function (): void {
    expect(ArchitectureRules::floatInMoneyCode(appFiles()))->toBe([]);

    // Each way a float gets in that the AST shows: a type, a cast, a literal, division, a negative power, the
    // float-returning functions and constants, and a call through a variable function name.
    $caught = ArchitectureRules::floatInMoneyCode([
        SourceFile::snippet('app/Platform/Money/A.php', 'namespace App\Platform\Money; class A { public float $x; function f(?float $a): int|float { return (float) $a; } }'),
        SourceFile::snippet('app/Modules/Fees/Calculation/B.php', 'namespace App\Modules\Fees\Calculation; class B { function f(int $a): int { $b = 1.5; $a /= 2; $a **= -1; return $a / 2 + 2 ** -1; } }'),
        SourceFile::snippet('app/Modules/Fees/Posting/C.php', 'namespace App\Modules\Fees\Posting; class C { function f(int $a, string $g): mixed { $f = "round"; settype($a, "float"); return [floatval($a), doubleval($a), round($a), floor($a), ceil($a), fdiv($a, 2), number_format($a), pow($a, 2), sqrt($a), fmod($a, 2), exp($a), log($a), log10($a), log1p($a), pi(), array_sum([$a]), array_product([$a]), $f($a), $g(...), is_float($a), intdiv($a, 2), fpow($a, 2), call_user_func("sqrt", $a), call_user_func_array("round", [$a]), array_map("floatval", [$a]), usort($l, "fdiv"), array_map("intval", [$a]), call_user_func("abs", $a)]; } }'),
        SourceFile::snippet('app/Modules/Ledger/Models/D.php', 'namespace App\Modules\Ledger\Models; class D { const R = 0.25; const P = M_PI; const E = \PHP_FLOAT_EPSILON; }'),
    ]);
    $what = array_map(fn (string $problem): string => preg_replace('/^\S+:\d+ uses /', '', $problem) ?? $problem, $caught);
    expect($what)->toEqualCanonicalizing([
        'the float type', 'the float type', 'the float type', 'a float cast',
        'a float literal', 'division', 'a power', 'division', 'a power',
        'settype()', 'floatval()', 'doubleval()', 'round()', 'floor()', 'ceil()', 'fdiv()', 'number_format()', 'pow()', 'sqrt()',
        'fmod()', 'exp()', 'log()', 'log10()', 'log1p()', 'pi()', 'array_sum()', 'array_product()',
        'a call through a variable function name', 'a call through a variable function name',
        'fpow()', 'sqrt() as a callable', 'round() as a callable', 'floatval() as a callable', 'fdiv() as a callable',
        'a float literal', 'the M_PI constant', 'the PHP_FLOAT_EPSILON constant',
    ])->and($caught[0])->toBe('app/Platform/Money/A.php:1 uses the float type');

    // Outside the money namespaces, a float is not this rule's business.
    expect(ArchitectureRules::floatInMoneyCode([
        SourceFile::snippet('app/Modules/People/E.php', 'namespace App\Modules\People; class E { public float $x = 1.5; }'),
    ]))->toBe([]);
});

it('bans numeric literals other than 0, 1 and 100 in Calculation and Posting', function (): void {
    expect(ArchitectureRules::numericLiteralsInMoneyRules(appFiles()))->toBe([]);

    // A default is data (a setting, a template row or a seed), never a number written into a rule: 12 months, 10
    // days, 6 places, a 5% rate. Zero, one and a hundred (a percentage) stay, as numbers or as strings; so does a
    // negative one, which is the literal 1. A string that is not a number is not this rule's business.
    $caught = ArchitectureRules::numericLiteralsInMoneyRules([
        SourceFile::snippet('app/Modules/Fees/Calculation/A.php', 'namespace App\Modules\Fees\Calculation; class A { const M = 12; function f(int $a): array { return [$a + 0, $a * 1, $a / 100, -1, $a - 10, 0x10, 1_400_000, 2.5]; } }'),
        SourceFile::snippet('app/Modules/Ledger/Posting/B.php', 'namespace App\Modules\Ledger\Posting; class B { function f(): int { return 2; } }'),
        SourceFile::snippet('app/Modules/Fees/Posting/C.php', "namespace App\\Modules\\Fees\\Posting; class C { function f(): array { return ['12', '0.05', '0', '1', '100', 'fees.charge', '2026-03-01', '1e3']; } }"),
    ]);

    expect($caught)->toBe([
        'app/Modules/Fees/Calculation/A.php:1 has the numeric literal 12',
        'app/Modules/Fees/Calculation/A.php:1 has the numeric literal 10',
        'app/Modules/Fees/Calculation/A.php:1 has the numeric literal 16',
        'app/Modules/Fees/Calculation/A.php:1 has the numeric literal 1400000',
        'app/Modules/Fees/Calculation/A.php:1 has the numeric literal 2.5',
        'app/Modules/Ledger/Posting/B.php:1 has the numeric literal 2',
        "app/Modules/Fees/Posting/C.php:1 has the numeric literal '12'",
        "app/Modules/Fees/Posting/C.php:1 has the numeric literal '0.05'",
        "app/Modules/Fees/Posting/C.php:1 has the numeric literal '1e3'",
    ]);

    // Elsewhere (an Action, a template, Platform\Money) a number is not this rule's business.
    expect(ArchitectureRules::numericLiteralsInMoneyRules([
        SourceFile::snippet('app/Modules/Fees/Actions/D.php', 'namespace App\Modules\Fees\Actions; class D { const DAYS = 10; }'),
        SourceFile::snippet('app/Platform/Money/E.php', 'namespace App\Platform\Money; class E { const PLACES = 6; }'),
        SourceFile::snippet('app/Modules/Fees/Templates/F.php', "namespace App\\Modules\\Fees\\Templates; class F { const RATE = '0.05'; }"),
    ]))->toBe([]);
});

it('never does arithmetic on ->chhetrum outside Platform\\Money', function (): void {
    expect(ArchitectureRules::chhetrumArithmetic(appFiles()))->toBe([]);

    // Each operator, either side, and the compound assignments; reading it (a cast, a query, a writer) is fine.
    $caught = ArchitectureRules::chhetrumArithmetic([
        SourceFile::snippet('app/Modules/Fees/Actions/A.php', 'namespace App\Modules\Fees\Actions; class A { function f($a, $b, int $t): mixed { $t += $a->chhetrum; $t -= $b?->chhetrum; return [$a->chhetrum + 1, 2 - $b->chhetrum, $a->chhetrum * 3, $a->chhetrum % 7, -$a->chhetrum, $a->chhetrum / 2, $a->chhetrum ** 2]; } }'),
        SourceFile::snippet('app/Modules/Fees/Queries/Ok.php', 'namespace App\Modules\Fees\Queries; class Ok { function f($a): mixed { return [\DB::table("x")->where("amount", ">", $a->chhetrum), (string) $a->chhetrum, [$a->chhetrum], $a->chhetrum === 0, $a->chhetrum > 5]; } }'),
        SourceFile::snippet('app/Platform/Money/Money.php', 'namespace App\Platform\Money; class Money { function plus(self $o): int { return $this->chhetrum + $o->chhetrum; } }'),
    ]);

    expect($caught)->toBe(array_fill(0, 9, 'app/Modules/Fees/Actions/A.php:1 does arithmetic on ->chhetrum'));
});

it('makes every class that writes a decision use ApprovalGuard', function (): void {
    expect(ArchitectureRules::decisionsWithoutGuard(appFiles()))->toBe([]);

    $caught = ArchitectureRules::decisionsWithoutGuard([
        SourceFile::snippet('app/Modules/Fees/Actions/ApproveA.php', 'namespace App\Modules\Fees\Actions; class ApproveA { function f($d, $u) { $d->forceFill(["decision" => "approved", "decided_by_user_id" => $u])->save(); } }'),
        SourceFile::snippet('app/Modules/Fees/Actions/ApproveB.php', 'namespace App\Modules\Fees\Actions; class ApproveB { function f($d, $u) { $d->decided_by_user_id = $u; } }'),
        SourceFile::snippet('app/Modules/Fees/Actions/ApproveOk.php', 'namespace App\Modules\Fees\Actions; use App\Platform\Approvals\ApprovalGuard; class ApproveOk { function __construct(private ApprovalGuard $g) {} function f($d, $u) { $this->g->assertMayDecide($d); $d->decided_by_user_id = $u; } }'),
        // Reading it, or naming it in a list, writes nothing.
        SourceFile::snippet('app/Modules/Fees/Queries/Ok.php', 'namespace App\Modules\Fees\Queries; class Ok { function f($d) { return [$d->decided_by_user_id, ["decided_by_user_id"], $d->where("decided_by_user_id", 1)]; } }'),
    ]);

    expect($caught)->toBe([
        'app/Modules/Fees/Actions/ApproveA.php:1 writes decided_by_user_id without ApprovalGuard',
        'app/Modules/Fees/Actions/ApproveB.php:1 writes decided_by_user_id without ApprovalGuard',
    ]);
});

it('names the fact purge setting only in BlueprintMacros and the test support helpers', function (): void {
    // Built here, so this file does not name them itself: the setting, and the constant that holds it.
    $names = ['sms.'.'purge_facts', 'PURGE_'.'FACTS'];
    $allowed = ['app/Platform/Database/BlueprintMacros.php'];

    $naming = [];
    foreach (SourceFile::in(['app', 'database', 'routes', 'config', 'bootstrap', 'bin', 'tests'], ['tests/Support']) as $file) {
        $code = (string) file_get_contents(SourceFile::root().'/'.$file->path);
        foreach ($names as $name) {
            if (! in_array($file->path, $allowed, true) && str_contains($code, $name)) {
                $naming[] = "{$file->path}: {$name}";
            }
        }
    }

    expect($naming)->toBe([]);
    expect((string) file_get_contents(SourceFile::root().'/app/Platform/Database/BlueprintMacros.php'))->toContain($names[0], $names[1]);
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

// --- Translations --------------------------------------------------------------------------

it('has every translation key the app uses in lang/en.json', function (): void {
    $files = SourceFile::cached(['app']);
    $keys = ArchitectureRules::translationKeys($files, viewDirectories(), base_path('lang/en.json'));

    expect($keys['used'])->not->toBeEmpty()
        // The kit's views are read too (a key used only in a kit view).
        ->and($keys['used'])->toContain('ui.table.empty_title');
    expect($keys['problems'])->toBe([]);
});

it('catches a missing translation key, in PHP, in a FieldError and in a Blade view', function (): void {
    $directory = sys_get_temp_dir().'/sms-lang-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents($directory.'/en.json', json_encode(['known.key' => 'Known', 'people.student.name_required' => 'Enter a name.']));
    file_put_contents($directory.'/view.blade.php', "{{ __('known.key') }} {!! __('view.missing', ['a' => 1]) !!} @lang('view.also_missing')");

    $files = [SourceFile::snippet('app/Modules/People/Actions/A.php', 'namespace App\Modules\People\Actions; use App\Platform\Http\FieldError; class A { function f($field) {
        __("known.key"); __("php.missing"); trans("trans.missing"); __($field);
        throw new FieldError("name", "people.student.name_required");
        throw new FieldError("name", "people.student.x_invalid");
        throw new FieldError($field, "people.student.{$field}_invalid");
    } }')];

    try {
        $result = ArchitectureRules::translationKeys($files, [$directory], $directory.'/en.json');
    } finally {
        exec('rm -rf '.escapeshellarg($directory));
    }

    $problems = implode("\n", $result['problems']);

    expect($result['problems'])->toHaveCount(6);
    expect($problems)->toContain('[php.missing]')->toContain('[trans.missing]')->toContain('[people.student.x_invalid]')
        ->toContain('[view.missing]')->toContain('[view.also_missing]')
        ->toContain('FieldError with a key that is not a string literal');
    expect($problems)->not->toContain('[known.key]');
    expect($problems)->not->toContain('[people.student.name_required]');
});

// --- Class discovery -----------------------------------------------------------------------

it('refuses a file whose class is not the one its path promises', function (): void {
    // Such a class would silently drop out of every walker (models, components, jobs).
    expect(fn () => ClassFinder::classes(['tests/Fixtures/Misnamed' => 'Tests\\Fixtures\\Misnamed\\']))
        ->toThrow(LogicException::class, 'tests/Fixtures/Misnamed/Wrong.php declares [Tests\\Fixtures\\Misnamed\\Other]');
});

/**
 * The module files under $directories (each `app/Modules/<Module>/<directory>`, at any depth) that name an Actions class
 * of any module, by a `use` or a fully qualified name (C13 review N1, C14 review M9).
 *
 * @param  list<string>  $directories
 * @param  array<string, string>  $extra  path => code, files the test adds (the canary)
 * @return list<string>
 */
function readsReachingForActions(array $directories, array $extra = []): array
{
    $files = $extra;
    foreach (glob(base_path('app/Modules/*'), GLOB_ONLYDIR) ?: [] as $module) {
        foreach ($directories as $directory) {
            if (! is_dir("{$module}/{$directory}")) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$module}/{$directory}", FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                    $files[substr($file->getPathname(), strlen(base_path()) + 1)] = (string) file_get_contents($file->getPathname());
                }
            }
        }
    }

    return array_keys(array_filter($files, fn (string $code): bool => preg_match('/App\\\\Modules\\\\\w+\\\\Actions\\\\/', $code) === 1));
}

it('keeps a module\'s Queries and Reports from naming its Actions: a read never reaches for a writer (C13 review N1, C14 review M9)', function (): void {
    expect(readsReachingForActions(['Queries', 'Reports']))->toBe([]);
});

it('catches an Action named in a nested Queries file, by import or by a fully qualified name (canary)', function (): void {
    expect(readsReachingForActions([], [
        'app/Modules/Fees/Queries/Schema/Imports.php' => "<?php\nuse App\\Modules\\Fees\\Actions\\SendFeeReminders;",
        'app/Modules/Fees/Reports/Inline.php' => "<?php\n\$x = \\App\\Modules\\Fees\\Actions\\RecordPayment::RECEIPT_COUNTER;",
        'app/Modules/Fees/Queries/Clean.php' => "<?php\nuse App\\Modules\\Fees\\Support\\ReceiptNumbers;",
    ]))->toBe(['app/Modules/Fees/Queries/Schema/Imports.php', 'app/Modules/Fees/Reports/Inline.php']);
});

it('lets only the listed callers write to the history as the system (AuditContext::asSystem)', function (): void {
    // asSystem drops the actor and the role from what is audited inside it: right only for a change that falls due by
    // the calendar or a data migration, never for something a user asked for. A new caller is added here on purpose.
    $allowed = [
        'app/Modules/People/Database/Migrations/2027_01_28_000002_keep_leaving_days_still_to_come_in_advance.php',
        'app/Modules/People/PeopleServiceProvider.php',
    ];
    $callers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php' && preg_match('/AuditContext::asSystem\\((?!\\))/', (string) file_get_contents($file->getPathname())) === 1) {
            $callers[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }
    sort($callers);

    expect($callers)->toBe($allowed);
});
