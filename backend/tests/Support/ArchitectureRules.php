<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Livewire\Attributes\Locked;
use ReflectionClass;

/**
 * The architecture rules, each a function from source files to violation messages (empty when clean).
 * The real tests feed them the app; the canary tests feed them deliberately broken snippets and fixtures.
 */
final class ArchitectureRules
{
    /** Methods that write a model; Livewire components must call an Action instead. */
    private const array WRITE_METHODS = [
        'save', 'update', 'delete', 'forceDelete', 'insert', 'upsert', 'increment', 'decrement', 'forceFill', 'push',
        'create', 'createMany', 'updateOrCreate', 'firstOrCreate',
        'saveQuietly', 'updateQuietly', 'deleteQuietly',
        'attach', 'sync', 'detach', 'syncWithoutDetaching', 'toggle',
    ];

    private const array WRITE_STATIC_METHODS = ['create', 'forceCreate', 'insert', 'upsert', 'updateOrCreate', 'firstOrCreate', 'destroy'];

    /** @var list<string> */
    private const array IDENTITY_CLASSES = ['UserIdentifier', 'SchoolLogin', 'ContactDirectory', 'LoginCode'];

    /** Global identity tables with no RLS: a query on them from anywhere else is a cross-school contact lookup. */
    private const array IDENTITY_TABLES = ['user_identifiers', 'login_codes'];

    /** The posted books' models, which only Modules\\Ledger references. */
    private const array JOURNAL_CLASSES = ['App\\Modules\\Ledger\\Models\\Journal', 'App\\Modules\\Ledger\\Models\\JournalLine'];

    /** The posting contract and its one implementation. */
    /** The Ledger module, whose own provider binds the Poster. */
    private const string POSTER_HOME = 'app/Modules/Ledger/';

    /** The Ledger's own files that define and bind the Poster, besides its Posting directory. */
    private const array POSTER_HOME_FILES = ['app/Modules/Ledger/Contracts/Poster.php', 'app/Modules/Ledger/LedgerServiceProvider.php'];

    private const array POSTER_CLASSES = ['App\\Modules\\Ledger\\Contracts\\Poster', 'App\\Modules\\Ledger\\Posting\\LedgerPoster'];

    /** The only files outside Platform\Identity that may name those tables (the list of global tables). */
    private const array IDENTITY_TABLE_LISTS = ['app/Platform/Database/GlobalTables.php'];

    /** DB facade methods a module may call: neither reads nor writes a table. */
    private const array DB_METHODS_ALLOWED_IN_MODULES = ['transaction', 'afterCommit'];

    /** Query-builder writes: they fire no model events, so they skip the audit and the login reconciliation. */
    /** The Action that resets Books setup, and its file (it may use the Platform reset methods). */
    private const string RESET_ACTION = 'App\\Modules\\Ledger\\Actions\\ResetBooksSetup';

    private const string RESET_ACTION_FILE = 'app/Modules/Ledger/Actions/ResetBooksSetup.php';

    /** The Platform methods a reset uses, which check no permission. */
    private const array RESET_METHODS = ['clearForReset', 'forgetAtReset'];

    private const array QUERY_WRITE_METHODS = ['update', 'delete', 'insert', 'upsert', 'insertOrIgnore', 'increment', 'decrement', 'truncate'];

    /** @var list<string> */
    private const array OWNER_FUNCTIONS = ['owner_usage_counts', 'support_grants_active'];

    private const string DEFINER_FUNCTIONS_FILE = 'app/Platform/Database/DefinerFunctions.php';

    /**
     * Module descriptors from manifests: the module's namespace and directory come from its provider.
     *
     * @param  list<ModuleManifest>  $manifests
     * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>
     */
    public static function modules(array $manifests): array
    {
        $modules = [];

        foreach ($manifests as $manifest) {
            $provider = new ReflectionClass($manifest->provider);

            $modules[] = [
                'key' => $manifest->key,
                'namespace' => $provider->getNamespaceName(),
                'directory' => ltrim(substr(dirname((string) $provider->getFileName()), strlen(SourceFile::root())), '/'),
                'dependsOn' => $manifest->dependsOn,
                'tier' => $manifest->tier,
            ];
        }

        return $modules;
    }

    /**
     * A module imports another only through Contracts\ or Events\, and only if it declares the dependency. A
     * declared core module (manifest tier 'core') may also be read directly: its Models\ classes and the enums at
     * its root (ARCHITECTURE 1.2: "every feature module may read their models directly"). Its Actions and other
     * internals stay off limits. A module's Database\Factories may name a declared module's factories (not its
     * models), to make the rows its own rows point at. Reading is all this gives: writes go through the owning module's Actions, which
     * crossModuleWrites checks as far as source text can show and review checks for the rest.
     *
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>  $modules
     * @return list<string>
     */
    public static function moduleImports(array $modules): array
    {
        $problems = [];

        foreach ($modules as $module) {
            foreach (SourceFile::in([$module['directory']]) as $file) {
                $reported = [];
                // A factory makes the rows its own rows hang off through the owning module's factory (a fee head's
                // income account, by the ledger's), never its model: so one factory may name another's.
                $inFactories = str_starts_with($file->path, $module['directory'].'/Database/Factories/');

                foreach ($file->references() as $reference) {
                    $other = self::moduleOf($reference['name'], $modules);

                    if ($other === null || $other['key'] === $module['key'] || isset($reported[$reference['name']])) {
                        continue;
                    }

                    $reported[$reference['name']] = true;

                    $inside = substr($reference['name'], strlen($other['namespace']) + 1);
                    $public = in_array(explode('\\', $inside)[0], ['Contracts', 'Events'], true)
                        || self::isReadableCoreClass($reference['name'], $other)
                        || ($inFactories && str_starts_with($inside, 'Database\\Factories\\'));

                    if (! in_array($other['key'], $module['dependsOn'], true)) {
                        $problems[] = "{$file->path}:{$reference['line']} module [{$module['key']}] uses [{$reference['name']}] but does not declare a dependency on [{$other['key']}]";
                    } elseif (! $public) {
                        $problems[] = "{$file->path}:{$reference['line']} module [{$module['key']}] uses [{$reference['name']}], which is not under Contracts\\ or Events\\";
                    }
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * No module writes another module's models (best effort). Reported, outside the owning module: a static
     * write on the model class (`Section::create()`), and a write at the end of a chain that starts on it
     * (`Section::query()->create()`, `Section::query()->where(...)->update()`). A module's Database\Factories
     * are exempt: a factory creates the core rows its own rows hang off, through the owning module's factories.
     *
     * Known limit: a model loaded into a variable first (`$section = Section::query()->find($id);
     * $section->update()`) is not seen. That case is for review: only the owning module's Actions write its rows.
     *
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>  $modules
     * @return list<string>
     */
    public static function crossModuleWrites(array $modules): array
    {
        $problems = [];
        $writes = array_values(array_unique([...self::WRITE_METHODS, ...self::WRITE_STATIC_METHODS, ...self::QUERY_WRITE_METHODS]));

        foreach ($modules as $module) {
            foreach (SourceFile::in([$module['directory']]) as $file) {
                if (str_contains($file->path, '/Database/Factories/')) {
                    continue;
                }

                $foreign = function (string $class) use ($module, $modules): bool {
                    $owner = self::moduleOf($class, $modules);

                    return $owner !== null && $owner['key'] !== $module['key']
                        && str_starts_with(substr($class, strlen($owner['namespace']) + 1), 'Models\\');
                };

                foreach ($file->staticCalls() as $call) {
                    if (in_array($call['method'], $writes, true) && $foreign($call['class'])) {
                        $problems[] = "{$file->path}:{$call['line']} module [{$module['key']}] writes another module's model with ".self::last($call['class'])."::{$call['method']}(); call the owning module's Action";
                    }
                }

                foreach ($file->chainedCalls() as $call) {
                    if (! in_array($call['method'], $writes, true) || ! str_starts_with($call['root'], 'static:')) {
                        continue;
                    }

                    $class = substr($call['root'], strlen('static:'), (int) strrpos($call['root'], '::') - strlen('static:'));

                    if ($foreign($class)) {
                        $problems[] = "{$file->path}:{$call['line']} module [{$module['key']}] writes another module's model with ".self::last($class)."::...->{$call['method']}(); call the owning module's Action";
                    }
                }
            }
        }

        sort($problems);

        return $problems;
    }

    /**
     * No Eloquent relation across modules: Models\ files may not import another module at all, except the models
     * and root enums of a declared core module (ARCHITECTURE 1.2), so a model may relate to a section or a year.
     *
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>  $modules
     * @return list<string>
     */
    public static function modelsStayInModule(array $modules): array
    {
        $problems = [];

        foreach ($modules as $module) {
            foreach (SourceFile::in([$module['directory'].'/Models']) as $file) {
                $reported = [];

                foreach ($file->references() as $reference) {
                    $other = self::moduleOf($reference['name'], $modules);

                    $readable = $other !== null && in_array($other['key'], $module['dependsOn'], true)
                        && self::isReadableCoreClass($reference['name'], $other);

                    if ($other !== null && $other['key'] !== $module['key'] && ! $readable && ! isset($reported[$reference['name']])) {
                        $reported[$reference['name']] = true;
                        $problems[] = "{$file->path}:{$reference['line']} model in [{$module['key']}] uses [{$reference['name']}] from [{$other['key']}]";
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * Dependency cycles and unknown dependencies in the manifests.
     *
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>  $modules
     * @return list<string>
     */
    public static function dependencyCycles(array $modules): array
    {
        $graph = [];

        foreach ($modules as $module) {
            $graph[$module['key']] = $module['dependsOn'];
        }

        $problems = [];

        foreach (array_keys($graph) as $key) {
            self::visit($key, [], $graph, $problems);
        }

        return array_values(array_unique($problems));
    }

    /**
     * @param  list<string>  $path
     * @param  array<string, list<string>>  $graph
     * @param  list<string>  $problems
     */
    private static function visit(string $key, array $path, array $graph, array &$problems): void
    {
        if (in_array($key, $path, true)) {
            $problems[] = 'dependency cycle: '.implode(' -> ', [...$path, $key]);

            return;
        }

        if (! isset($graph[$key])) {
            $problems[] = "unknown module [{$key}] in a dependsOn list";

            return;
        }

        foreach ($graph[$key] as $next) {
            self::visit($next, [...$path, $key], $graph, $problems);
        }
    }

    /**
     * Http and Livewire code stays thin: no DB facade, no Poster, no other module. The one exception is the
     * ARCHITECTURE 1.2 rule moduleImports applies: a module's screens and controllers may read the Models\ and
     * root enums of a core-tier module it declares in dependsOn (a section picker, a year column). Nothing wider:
     * not that module's Actions or other internals, not an undeclared core module, not a feature module, and
     * nothing at all from Platform code.
     *
     * @param  list<SourceFile>  $files
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>  $modules
     * @return list<string>
     */
    public static function thinEntryPoints(array $files, array $modules): array
    {
        $problems = [];

        foreach ($files as $file) {
            $segments = explode('/', $file->path);

            if (! in_array('Http', $segments, true) && ! in_array('Livewire', $segments, true)) {
                continue;
            }

            $own = null;
            $ownModule = null;

            foreach ($modules as $module) {
                if (str_starts_with($file->path, $module['directory'].'/')) {
                    $own = $module['key'];
                    $ownModule = $module;
                }
            }

            foreach ($file->references() as $reference) {
                $short = self::last($reference['name']);
                $other = self::moduleOf($reference['name'], $modules);

                if ($short === 'DB') {
                    $problems[] = "{$file->path}:{$reference['line']} uses the DB facade";
                } elseif (str_ends_with($short, 'Poster')) {
                    $problems[] = "{$file->path}:{$reference['line']} uses [{$reference['name']}]; posting belongs in an Action";
                } elseif ($other !== null && $other['key'] !== $own && ! (
                    $ownModule !== null
                    && in_array($other['key'], $ownModule['dependsOn'], true)
                    && self::isReadableCoreClass($reference['name'], $other)
                )) {
                    $problems[] = "{$file->path}:{$reference['line']} uses [{$reference['name']}] from module [{$other['key']}]";
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * The DB facade (every method but transaction and afterCommit) and withoutGlobalScope only in Platform and
     * the Queries directories. A module reads and writes through its models, so the school scope, the audit and
     * the login reconciliation all apply. A migration that needs SQL the schema builder lacks (a CHECK, a partial
     * unique index, a trigger) uses the Blueprint macros of Platform\Database\BlueprintMacros (checkConstraint,
     * uniqueWhere, matchingParents, ...): the sanctioned route, with the SQL a literal in the migration.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function rawDatabaseAccess(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (self::mayQueryDirectly($file)) {
                continue;
            }

            foreach ($file->staticCalls() as $call) {
                if (self::last($call['class']) === 'DB' && ! in_array($call['method'], self::DB_METHODS_ALLOWED_IN_MODULES, true)) {
                    $problems[] = "{$file->path}:{$call['line']} calls DB::{$call['method']}() outside Platform and Queries";
                }
            }

            foreach ($file->methodCalls() as $call) {
                if (in_array($call['method'], ['withoutGlobalScope', 'withoutGlobalScopes'], true)) {
                    $problems[] = "{$file->path}:{$call['line']} calls {$call['method']}() outside Platform and Queries";
                }
            }

            foreach ($file->staticCalls() as $call) {
                if (in_array($call['method'], ['withoutGlobalScope', 'withoutGlobalScopes'], true)) {
                    $problems[] = "{$file->path}:{$call['line']} calls {$call['method']}() outside Platform and Queries";
                }
            }
        }

        return $problems;
    }

    /**
     * No query-builder write outside Platform and the Queries directories: update, delete, insert, upsert,
     * insertOrIgnore, increment, decrement or truncate reached through `Model::query()`, `Model::where...`, a
     * static call on the model, or a relation or builder returned by another call. Such a write fires no model
     * events. A call on a loaded model (`$staff->update()`, `$role->delete()`) is fine.
     *
     * Known limit: a builder kept in a variable or property first (`$query = Staff::query(); $query->update()`)
     * looks like a loaded model and is not flagged.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function queryWrites(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (self::mayQueryDirectly($file)) {
                continue;
            }

            foreach ($file->chainedCalls() as $call) {
                if (! in_array($call['method'], self::QUERY_WRITE_METHODS, true)) {
                    continue;
                }

                $static = str_starts_with($call['root'], 'static:') ? substr($call['root'], strlen('static:')) : null;

                // Facades (Storage::disk()->delete(), ...) are not models; the DB facade has its own rule.
                if ($static !== null && str_starts_with($static, 'Illuminate\\Support\\Facades\\')) {
                    continue;
                }

                if ($static !== null || $call['depth'] > 0) {
                    $problems[] = "{$file->path}:{$call['line']} writes with ->{$call['method']}() on a query, which fires no model events; write through a loaded model, or move it to a Queries class";
                }
            }

            foreach ($file->staticCalls() as $call) {
                $class = self::last($call['class']);

                if (in_array($call['method'], self::QUERY_WRITE_METHODS, true)
                    && ! in_array($class, ['parent', 'self', 'static', 'DB'], true)
                    && ! str_starts_with($call['class'], 'Illuminate\\Support\\Facades\\')) {
                    $problems[] = "{$file->path}:{$call['line']} writes with {$class}::{$call['method']}(), which fires no model events; write through a loaded model, or move it to a Queries class";
                }
            }
        }

        return $problems;
    }

    /**
     * One database connection: no class under app/ declares a `$connection` property (a model on another
     * connection would carry no school setting), and nothing asks the DB facade for a connection by name.
     *
     * @param  list<SourceFile>  $files  files under app/
     * @return list<string>
     */
    public static function namedConnections(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            foreach ($file->declaredProperties() as $property) {
                if ($property['name'] === 'connection') {
                    $problems[] = "{$file->path}:{$property['line']} declares \$connection; every model uses the default connection";
                }
            }

            foreach ($file->staticCallsWithArguments() as $call) {
                if (self::last($call['class']) === 'DB' && $call['method'] === 'connection' && $call['arguments'] > 0) {
                    $problems[] = "{$file->path}:{$call['line']} names a database connection; app code uses the default one";
                }
            }
        }

        return $problems;
    }

    /** Platform and the Queries directories may query the database directly. */
    private static function mayQueryDirectly(SourceFile $file): bool
    {
        return str_starts_with($file->path, 'app/Platform/') || in_array('Queries', explode('/', $file->path), true);
    }

    /**
     * @param  list<class-string>  $classes
     * @return list<string>
     */
    public static function queuedClasses(array $classes): array
    {
        $problems = [];

        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);

            if (! $reflection->implementsInterface(ShouldQueue::class)) {
                continue;
            }

            if ($class === SchoolJob::class || $class === PlatformJob::class) {
                continue;
            }

            if ($reflection->isSubclassOf(Mailable::class) || $reflection->isSubclassOf(Notification::class)) {
                $problems[] = "[{$class}] is a Mailable or Notification that implements ShouldQueue; queue a job that sends it";
            } elseif (! $reflection->isSubclassOf(SchoolJob::class) && ! $reflection->isSubclassOf(PlatformJob::class)) {
                $problems[] = "[{$class}] is ShouldQueue but extends neither SchoolJob nor PlatformJob";
            }
        }

        return $problems;
    }

    /**
     * Every SchoolJob or PlatformJob subclass that declares a constructor calls parent::__construct() in it
     * (that is where the school is captured and afterCommit is set).
     *
     * @param  list<class-string>  $classes
     * @return list<string>
     */
    public static function jobConstructors(array $classes): array
    {
        $problems = [];

        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);

            if (! $reflection->isSubclassOf(SchoolJob::class) && ! $reflection->isSubclassOf(PlatformJob::class)) {
                continue;
            }

            $path = (string) $reflection->getFileName();
            $source = new SourceFile(ltrim(substr($path, strlen(SourceFile::root())), '/'), (string) file_get_contents($path));

            if ($source->constructorCallsParent() === false) {
                $problems[] = "[{$class}] has a constructor that does not call parent::__construct()";
            }
        }

        return $problems;
    }

    /** The money namespaces, as backend paths: Platform\Money, any Posting or Calculation directory, the Ledger module. */
    public const string MONEY_PATHS = '#^app/(Platform/Money/|Modules/Ledger/|.*/(Posting|Calculation)/)#';

    /**
     * No float in the money namespaces (ARCHITECTURE 3.2, MONEY_PATHS): amounts there are int chhetrum and rates are
     * decimal strings. `is_float()` stays allowed, since Money uses it to detect an int overflow. See
     * SourceFile::floatUses() for what is caught and what is left to PHPStan.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function floatInMoneyCode(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (preg_match(self::MONEY_PATHS, $file->path) !== 1) {
                continue;
            }

            foreach ($file->floatUses() as $use) {
                $problems[] = "{$file->path}:{$use['line']} uses {$use['what']}";
            }
        }

        return $problems;
    }

    /** Where money rules are written: any Posting or Calculation directory (as in MONEY_PATHS). */
    public const string MONEY_RULE_PATHS = '#^app/.*/(Posting|Calculation)/#';

    /** The only numbers a money rule may write: nothing, one, and a hundred (a percentage). */
    private const array ALLOWED_LITERALS = [0, 1, 100];

    /**
     * No numeric literal but 0, 1 and 100 in `*\Calculation` and `*\Posting` (plan Global Constraints, "defaults
     * are data"), and no numeric string but '0', '1' and '100' (a rate is a decimal string): every D-number default
     * (months, days, rates, places) reaches a rule as an input, from a setting, a template row or a seed, never as a
     * number written into it.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function numericLiteralsInMoneyRules(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (preg_match(self::MONEY_RULE_PATHS, $file->path) !== 1) {
                continue;
            }

            foreach ($file->numericLiterals(self::ALLOWED_LITERALS) as $literal) {
                $problems[] = "{$file->path}:{$literal['line']} has the numeric literal {$literal['value']}";
            }
        }

        return $problems;
    }

    /**
     * Outside Platform\Money, `->chhetrum` is read only to cast, query or store it, never as an operand of arithmetic
     * (Phase A review M8): sums, splits and rates go through Money, whose arithmetic detects overflow and rounds
     * by its rules. Covers every path, not only MONEY_PATHS: a Fees Action or Query is outside those.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function chhetrumArithmetic(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (str_starts_with($file->path, 'app/Platform/Money/')) {
                continue;
            }

            foreach ($file->chhetrumArithmetic() as $line) {
                $problems[] = "{$file->path}:{$line} does arithmetic on ->chhetrum";
            }
        }

        return $problems;
    }

    /**
     * A class that writes a decision (`decided_by_user_id`) references ApprovalGuard (ARCHITECTURE 3.13): the
     * database keeps a decided row as it was ({table}_decided), but only the guard can say who may decide it.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function decisionsWithoutGuard(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            $writes = $file->decisionWrites();
            $guarded = in_array(ApprovalGuard::class, array_column($file->references(), 'name'), true);

            if ($writes !== [] && ! $guarded) {
                $problems[] = "{$file->path}:{$writes[0]} writes decided_by_user_id without ApprovalGuard";
            }
        }

        return $problems;
    }

    /**
     * SoftDeletes everywhere.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function softDeletes(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            foreach ($file->references() as $reference) {
                if ($reference['name'] === 'Illuminate\Database\Eloquent\SoftDeletes') {
                    $problems[] = "{$file->path}:{$reference['line']} uses SoftDeletes";

                    break;
                }
            }

            foreach ($file->methodCalls() as $call) {
                if (in_array($call['method'], ['softDeletes', 'softDeletesTz', 'withTrashed', 'onlyTrashed'], true)) {
                    $problems[] = "{$file->path}:{$call['line']} calls {$call['method']}()";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function envOutsideConfig(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            foreach ($file->functionCalls() as $call) {
                if ($call['name'] === 'env') {
                    $problems[] = "{$file->path}:{$call['line']} calls env() outside config/";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  list<SourceFile>  $files  module files only
     * @return list<string>
     */
    public static function cacheFacadeInModules(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            foreach ($file->references() as $reference) {
                // The facade by its full name, or by the global `\Cache` alias.
                if (in_array($reference['name'], ['Illuminate\\Support\\Facades\\Cache', 'Cache'], true)) {
                    $problems[] = "{$file->path}:{$reference['line']} uses the Cache facade in a module";

                    break;
                }
            }

            foreach ($file->functionCalls() as $call) {
                if ($call['name'] === 'cache') {
                    $problems[] = "{$file->path}:{$call['line']} calls cache() in a module";
                }
            }
        }

        return $problems;
    }

    /**
     * Carbon::today(), today() and now()->toDateString() belong to SchoolClock only.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function clockCalls(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if ($file->path === 'app/Platform/Tenancy/SchoolClock.php') {
                continue;
            }

            foreach ($file->staticCalls() as $call) {
                if ($call['method'] === 'today' && in_array(self::last($call['class']), ['Carbon', 'CarbonImmutable', 'Date'], true)) {
                    $problems[] = "{$file->path}:{$call['line']} calls {$call['class']}::today(); use SchoolClock::today()";
                }
            }

            foreach ($file->functionCalls() as $call) {
                if ($call['name'] === 'today') {
                    $problems[] = "{$file->path}:{$call['line']} calls today(); use SchoolClock::today()";
                }
            }

            // Anywhere down a chain that starts at now() or today(): now($tz)->startOfDay()->toDateString().
            foreach ($file->chainedCalls() as $call) {
                if ($call['method'] === 'toDateString'
                    && preg_match('/^(function:(now|today)|static:.*(Carbon|CarbonImmutable|Date)::(now|today))$/', $call['root']) === 1) {
                    $problems[] = "{$file->path}:{$call['line']} takes a date string from the clock; use SchoolClock::today()";
                }
            }
        }

        return $problems;
    }

    /**
     * Identity and owner internals stay in the namespaces that own them.
     *
     * @param  list<SourceFile>  $files  every file under app/
     * @return list<string>
     */
    public static function identityAccess(array $files): array
    {
        // Migrations may name the global identity tables (they create them, or point a foreign key at them); the list of
        // global tables and the definer functions' allow-list name them too.
        $mayName = fn (SourceFile $file): bool => self::inMigrations($file) || in_array($file->path, [...self::IDENTITY_TABLE_LISTS, self::DEFINER_FUNCTIONS_FILE], true);

        $problems = [
            ...self::reservedTo($files, 'Platform\\Identity', ['app/Platform/Identity/'], ['App\\Platform\\Identity\\Models\\UserIdentifier', 'App\\Platform\\Identity\\Models\\LoginCode'], array_combine(self::IDENTITY_TABLES, array_map(fn (string $table): string => '/\b'.$table.'\b/', self::IDENTITY_TABLES)), $mayName),
            // school_logins is a tenant table on no list of global tables: outside Identity and Authorization, only the
            // migrations and the definer functions' lookup list name it.
            ...self::reservedTo($files, 'Platform\\Identity and Platform\\Authorization', ['app/Platform/Identity/', 'app/Platform/Authorization/'], ['App\\Platform\\Identity\\Models\\SchoolLogin'], ['school_logins' => '/\bschool_logins\b/'], fn (SourceFile $file): bool => self::inMigrations($file) || $file->path === self::DEFINER_FUNCTIONS_FILE),
        ];

        foreach ($files as $file) {
            $inIdentity = str_starts_with($file->path, 'app/Platform/Identity/');

            if (str_starts_with($file->path, 'app/Modules/')) {
                foreach ($file->references() as $reference) {
                    $short = self::last($reference['name']);
                    if (in_array($short, self::IDENTITY_CLASSES, true)) {
                        $problems[] = "{$file->path}:{$reference['line']} module code uses {$short}";
                    }
                }
            }

            if ($file->path === self::DEFINER_FUNCTIONS_FILE) {
                continue; // the allow-list of function names lives here
            }

            $inTenancy = str_starts_with($file->path, 'app/Platform/Tenancy/') || str_starts_with($file->path, 'app/Platform/Database/');

            foreach ($file->strings() as $string) {
                // The RLS setting is written by CurrentSchool and read by the policy the tenant() macro creates.
                if ((str_contains($string, 'app.school_id') || preg_match('/\bset_config\b/', $string) === 1) && ! $inTenancy) {
                    $problems[] = "{$file->path} touches the app.school_id setting; only Platform\\Tenancy and Platform\\Database may";
                }

                if (preg_match('/\bidentity_[a-z_]+/', $string) === 1 && ! $inIdentity) {
                    $problems[] = "{$file->path} mentions an identity_* function; only Platform\\Identity may";
                }

                foreach (self::OWNER_FUNCTIONS as $function) {
                    if (str_contains($string, $function) && ! str_starts_with($file->path, 'app/Platform/Owner/')) {
                        $problems[] = "{$file->path} mentions {$function}; only Platform\\Owner may";
                    }
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Only Modules\Ledger reaches the posted books (ARCHITECTURE 4.3): others post through Ledger\Contracts\Poster
     * and read through the ledger's contracts.
     *
     * @param  list<SourceFile>  $files  every file under app/
     * @return list<string>
     */
    public static function journalAccess(array $files): array
    {
        return self::reservedTo($files, 'Modules\\Ledger', ['app/Modules/Ledger/'], self::JOURNAL_CLASSES, [
            'journal_lines' => '/\bjournal_lines\b/',
            'journals' => '/^journals$|\b(from|join|into|update|table)\s+"?journals\b/i',
        ]);
    }

    /**
     * The Poster is called by Actions only (ARCHITECTURE 4.3), an allow-list: a file may reference it only in an
     * Actions directory, or inside the Ledger where it is defined, implemented and bound (Contracts\Poster.php,
     * Posting\, the Ledger's own provider). Everywhere else is reported, naming the place: Http and Livewire code (thin
     * entry points), a listener (a Listeners directory, a class named *Listener, or any file that registers one:
     * Event::listen or ::subscribe, ->listen on a dispatcher variable or on app('events'), which runs apart from the
     * transaction of the document it heard about, or after it, so money could move without its journal), a provider,
     * or anywhere else outside an Action. An Action that registers a listener is reported too.
     *
     * @param  list<SourceFile>  $files  every file under app/
     * @return list<string>
     */
    public static function posterCallers(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            $segments = explode('/', $file->path);
            $registersListener = array_any($file->staticCalls(), fn (array $call): bool => $call['class'] === 'Illuminate\\Support\\Facades\\Event' && in_array($call['method'], ['listen', 'subscribe'], true))
                || array_any($file->chainedCalls(), fn (array $call): bool => $call['method'] === 'listen' && in_array($call['root'], ['variable', 'function:app', 'function:resolve'], true));
            $place = match (true) {
                in_array('Http', $segments, true) => 'Http',
                in_array('Livewire', $segments, true) => 'Livewire',
                in_array('Listeners', $segments, true), str_ends_with($file->path, 'Listener.php'), $registersListener => 'a listener',
                in_array($file->path, self::POSTER_HOME_FILES, true), str_starts_with($file->path, self::POSTER_HOME.'Posting/') => null,
                str_starts_with($file->path, 'app/Providers/') || str_ends_with($file->path, 'ServiceProvider.php') => 'a provider',
                in_array('Actions', $segments, true) => null,
                default => 'outside an Action',
            };

            if ($place === null) {
                continue;
            }

            foreach ($file->references() as $reference) {
                if (in_array($reference['name'], self::POSTER_CLASSES, true)) {
                    $problems[] = "{$file->path}:{$reference['line']} calls the Poster from {$place}; post from an Action";
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * A module's setup is reset only by the platform owner at the console (Phase B review I7): ResetBooksSetup is used
     * only from a Console directory, and SaveSetting::clearForReset() and SwitchModule::forgetAtReset(), which check no
     * permission, are called only from a Console directory or a reset Action (an Actions/Reset*.php). Their own
     * definitions aside, any other use is reported.
     *
     * @param  list<SourceFile>  $files  every file under app/
     * @return list<string>
     */
    public static function resetCallers(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            $segments = explode('/', $file->path);
            $console = in_array('Console', $segments, true);
            $resetAction = in_array('Actions', $segments, true) && str_starts_with(basename($file->path), 'Reset');

            if (! $console && $file->path !== self::RESET_ACTION_FILE) {
                foreach ($file->references() as $reference) {
                    if ($reference['name'] === self::RESET_ACTION) {
                        $problems[] = "{$file->path}:{$reference['line']} uses ".self::RESET_ACTION.'; only a console command may reset a setup';
                    }
                }
            }

            if (! $console && ! $resetAction) {
                foreach ($file->methodCalls() as $call) {
                    if (in_array($call['method'], self::RESET_METHODS, true)) {
                        $problems[] = "{$file->path}:{$call['line']} calls {$call['method']}(); only a console command or a reset Action may";
                    }
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Every Action that calls the Poster is driven by an operation of the money property generator (design 10.2,
     * ARCHITECTURE 1.5 step 6): a class in an Actions directory that references the Poster, and is not one of
     * $registered (the Action classes Operations::all() names), is reported.
     *
     * @param  list<SourceFile>  $files
     * @param  list<string>  $registered
     * @return list<string>
     */
    public static function unregisteredPosterActions(array $files, array $registered): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (! self::isAction($file)) {
                continue;
            }

            $class = $file->className();
            foreach ($file->references() as $reference) {
                if (in_array($reference['name'], self::POSTER_CLASSES, true) && ! in_array($class, $registered, true)) {
                    $problems[] = "{$file->path}:{$reference['line']} {$class} calls the Poster but has no operation in tests/Support/Money/Operations.php";
                    break;
                }
            }
        }

        return $problems;
    }

    /**
     * Every posting recipe has a worked-example test and an operation in the money property generator (design 10.4,
     * "Posting coverage"): each public static method of a class in a `app/Modules/<Module>/Posting` directory of
     * $modules must be called from one of $examples (the `tests/Modules/<Module>/Posting` worked examples), and
     * reached from one of the Action classes of $modules in $registered (those Operations::all() names): called by the
     * Action itself, or by a recipe it reaches (ChargeCancelled::of reaches opening(), and every adjustment recipe
     * AdjustmentJournal). A class with no public static method is not a recipe (the Poster itself, LedgerPoster: every
     * operation posts through it, and PosterTest is its test) and is left out. Static on both halves: an example need
     * assert nothing, and a call on a branch the generator never draws counts (the dynamic backstop is the property
     * test's every-operation-done rule).
     *
     * @param  list<SourceFile>  $modules
     * @param  list<SourceFile>  $examples
     * @param  list<string>  $registered
     * @return list<string>
     */
    public static function uncoveredPostingRecipes(array $modules, array $examples, array $registered): array
    {
        $recipes = [];
        foreach (self::postingFiles($modules) as $file) {
            foreach ($file->publicStaticMethods() as $recipe => $calls) {
                $recipes[$recipe] = ['path' => $file->path, 'calls' => $calls];
            }
        }

        $exampled = [];
        foreach ($examples as $file) {
            foreach ($file->staticCalls() as $call) {
                $exampled["{$call['class']}::{$call['method']}"] = true;
            }
        }

        // What the registered Actions call, then every recipe those call, until nothing new is reached.
        $reached = [];
        $queue = [];
        foreach ($modules as $file) {
            if (self::isAction($file) && in_array($file->className(), $registered, true)) {
                foreach ($file->staticCalls() as $call) {
                    $queue[] = "{$call['class']}::{$call['method']}";
                }
            }
        }
        while ($queue !== []) {
            $call = array_pop($queue);
            if (isset($reached[$call]) || ! isset($recipes[$call])) {
                continue;
            }
            $reached[$call] = true;
            array_push($queue, ...$recipes[$call]['calls']);
        }

        $problems = [];
        foreach ($recipes as $recipe => ['path' => $path]) {
            if (! isset($exampled[$recipe])) {
                $problems[] = "{$path} {$recipe} has no worked-example test in tests/Modules/*/Posting";
            }
            if (! isset($reached[$recipe])) {
                $problems[] = "{$path} {$recipe} is reached by no Action of an operation in tests/Support/Money/Operations.php";
            }
        }

        return $problems;
    }

    /**
     * The files of $files in a module's Posting directory.
     *
     * @param  list<SourceFile>  $files
     * @return list<SourceFile>
     */
    public static function postingFiles(array $files): array
    {
        return array_values(array_filter($files, fn (SourceFile $file): bool => (bool) preg_match('#^app/Modules/[^/]+/Posting/#', $file->path)));
    }

    /** Whether $file is in an Actions directory (how the Poster rails tell an Action). */
    private static function isAction(SourceFile $file): bool
    {
        return in_array('Actions', explode('/', $file->path), true);
    }

    /**
     * Classes and tables only $owner (the code under $paths) may reach: elsewhere, a reference to one of $classes
     * (fully qualified) or a string matching a table's pattern is a problem, unless $mayNameTables lets that file
     * name the tables.
     *
     * @param  list<SourceFile>  $files
     * @param  list<string>  $paths
     * @param  list<string>  $classes
     * @param  array<string, string>  $tables  table => the pattern a string naming it matches
     * @param  (Closure(SourceFile): bool)|null  $mayNameTables
     * @return list<string>
     */
    public static function reservedTo(array $files, string $owner, array $paths, array $classes, array $tables, ?Closure $mayNameTables = null): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (array_any($paths, fn (string $path): bool => str_starts_with($file->path, $path))) {
                continue;
            }

            foreach ($file->references() as $reference) {
                if (in_array($reference['name'], $classes, true)) {
                    $problems[] = "{$file->path}:{$reference['line']} only {$owner} may use ".self::last($reference['name']);
                }
            }

            if ($mayNameTables !== null && $mayNameTables($file)) {
                continue;
            }

            foreach ($file->strings() as $string) {
                foreach ($tables as $table => $pattern) {
                    if (preg_match($pattern, $string) === 1) {
                        $problems[] = "{$file->path} names the {$table} table; only {$owner} may";
                    }
                }
            }
        }

        return array_values(array_unique($problems));
    }

    private static function inMigrations(SourceFile $file): bool
    {
        return str_contains($file->path, '/Database/Migrations/') || str_starts_with($file->path, 'database/migrations/');
    }

    /** The one class that may write to, read from or name the website photos' public disk (ARCHITECTURE 8.1). */
    public const string PUBLIC_IMAGES = 'app/Platform/Files/PublicImages.php';

    /**
     * The public photo area (ARCHITECTURE 8.1, website photos) is reached only through Platform\Files\PublicImages:
     * no other file names `files.public_disk`, its env value, the `website` disk's config or its `website-media`
     * link, or asks the storage for the `website` disk by name (`Storage::disk('website')`). So nothing but a
     * re-encoded copy of a website photo can be written there. config/ (which defines the disk) is not scanned.
     *
     * @param  list<SourceFile>  $files  every file under app/, routes/, database/ and bootstrap/
     * @return list<string>
     */
    public static function publicDiskNames(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if ($file->path === self::PUBLIC_IMAGES) {
                continue;
            }

            foreach ($file->strings() as $string) {
                if (preg_match('/public_disk|WEBSITE_DISK|website-media|filesystems\.disks\.website\b/', $string) === 1) {
                    $problems[] = "{$file->path} names the public photo disk ({$string}); only PublicImages may";
                }
            }

            foreach ($file->callsWithStringArgument('disk') as $call) {
                if (strtolower(trim($call['argument'])) === 'website') {
                    $problems[] = "{$file->path}:{$call['line']} opens the website disk; only PublicImages may";
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * The SMS gateway (anything in App\Platform\Identity\Sms: the SmsSender and its drivers) is reached only by
     * Platform\Notifications, which meters every school SMS, and Platform\Identity, which sends login codes, metered
     * to the platform. AppServiceProvider binds the driver.
     *
     * @param  list<SourceFile>  $files  every file under app/
     * @return list<string>
     */
    public static function smsSenderUse(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (str_starts_with($file->path, 'app/Platform/Notifications/') || str_starts_with($file->path, 'app/Platform/Identity/')
                || $file->path === 'app/Providers/AppServiceProvider.php') {
                continue;
            }

            foreach ($file->references() as $reference) {
                if (str_starts_with(ltrim($reference['name'], '\\'), 'App\\Platform\\Identity\\Sms\\')) {
                    $problems[] = "{$file->path}:{$reference['line']} uses {$reference['name']}; send through the Notifier";
                }
            }
        }

        return $problems;
    }

    /**
     * A core module never imports a feature module that builds on it (design 4.3): People reaches Fees only through
     * its own Contracts (EnrolmentChangeGate), which Fees implements. Every reference from $files (the core module's)
     * into $feature's namespace, string literals included, since a class name in a string is a reference too.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function coreImportsFeature(array $files, string $feature): array
    {
        $problems = [];
        $prefix = 'App\\Modules\\'.$feature.'\\';

        foreach ($files as $file) {
            foreach ($file->references() as $reference) {
                if (str_starts_with($reference['name'], $prefix)) {
                    $problems[] = "{$file->path}:{$reference['line']} imports [{$reference['name']}]";
                }
            }
            foreach ($file->strings() as $string) {
                if (str_starts_with(ltrim($string, '\\'), $prefix)) {
                    $problems[] = "{$file->path} names [{$string}]";
                }
            }
        }

        return $problems;
    }

    /**
     * The accounting feature modules (Payables, and Banking after it) reach the rest of the system only through
     * Platform\ and Ledger\Contracts\ (accounting plan, Global Constraints: they never import each other, Fees, People
     * or School, and meet only in the ledger). Every reference from $files (the module's own, under $module) into
     * another module's namespace that is not Ledger\Contracts\, string literals included. The module's own
     * Database\Factories may name the ledger's factories (not its models), as moduleImports lets any module's.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function reachesOnlyLedgerContracts(array $files, string $module): array
    {
        $own = 'App\\Modules\\'.$module.'\\';
        $outside = fn (string $name): bool => str_starts_with($name, 'App\\Modules\\') && ! str_starts_with($name.'\\', $own)
            && ! str_starts_with($name, 'App\\Modules\\Ledger\\Contracts\\');
        $problems = [];

        foreach ($files as $file) {
            // A factory makes the ledger rows its own rows point at through the ledger's own factory (as moduleImports
            // lets every module's factories), never its model.
            $factory = str_contains($file->path, '/Modules/'.$module.'/Database/Factories/');
            foreach ($file->references() as $reference) {
                if ($factory && str_starts_with($reference['name'], 'App\\Modules\\Ledger\\Database\\Factories\\')) {
                    continue;
                }
                if ($outside($reference['name'])) {
                    $problems[] = "{$file->path}:{$reference['line']} uses [{$reference['name']}]";
                }
            }
            foreach ($file->strings() as $string) {
                if ($outside(ltrim($string, '\\'))) {
                    $problems[] = "{$file->path} names [{$string}]";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  list<SourceFile>  $files  files under app/Platform
     * @return list<string>
     */
    public static function platformImportsModules(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            foreach ($file->references() as $reference) {
                if (str_starts_with($reference['name'], 'App\Modules\\')) {
                    $problems[] = "{$file->path}:{$reference['line']} Platform imports [{$reference['name']}]";
                }
            }
        }

        return $problems;
    }

    /**
     * Livewire components never write models themselves.
     *
     * @return list<string>
     */
    public static function livewireWrites(SourceFile $file): array
    {
        $problems = [];

        foreach ($file->methodCalls() as $call) {
            if (in_array($call['method'], self::WRITE_METHODS, true)) {
                $problems[] = "{$file->path}:{$call['line']} writes a model with ->{$call['method']}(); call an Action";
            }
        }

        foreach ($file->staticCalls() as $call) {
            if (in_array($call['method'], self::WRITE_STATIC_METHODS, true)) {
                $problems[] = "{$file->path}:{$call['line']} writes a model with ::{$call['method']}(); call an Action";
            }
        }

        return $problems;
    }

    /**
     * Public properties that hold an id must be #[Locked]: `id`, `*Id`, `*_id`, and the list forms `*Ids` and
     * `*_ids`, declared or promoted in the constructor.
     *
     * @return list<string>
     */
    public static function livewireUnlockedIds(SourceFile $file): array
    {
        $problems = [];

        foreach ($file->publicProperties(Locked::class) as $property) {
            if (! $property['locked'] && preg_match('/^id$|(Id|_id)s?$/', $property['name']) === 1) {
                $problems[] = "{$file->path}:{$property['line']} public \${$property['name']} must be #[Locked]";
            }
        }

        return $problems;
    }

    /**
     * Livewire components are classes (LivewireWalker finds only those). Reports single-file and multi-file
     * components: a file with the ⚡ prefix, or one in which anything extends a class named Component.
     *
     * @param  list<string>  $directories  absolute view directories; missing ones are skipped
     * @return list<string>
     */
    public static function nonClassLivewireComponents(array $directories): array
    {
        $problems = [];

        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                    continue;
                }

                $text = (string) file_get_contents($file->getPathname());
                $relative = substr($file->getPathname(), strlen($directory) + 1);

                // `extends Component` (any namespace) anywhere in a view file: an anonymous component class, whatever
                // sits between `new` and `class` (an attribute, `readonly`). Blade's `@extends('layout')` has no
                // class name after it, so it does not match.
                if (str_contains($file->getFilename(), '⚡') || preg_match('/\bextends\s+\\\\?(?:\w+\\\\)*Component\b/', $text) === 1) {
                    $problems[] = "{$relative} is a single-file or multi-file Livewire component; write a class component under a Livewire directory";
                }
            }
        }

        sort($problems);

        return $problems;
    }

    /**
     * Every translation key the code uses exists in the language file: literal `__()`, `trans()` and
     * `trans_choice()` keys in PHP, the same and `@lang()` in Blade views, and every FieldError message key
     * (which must be a string literal so it can be checked). Keys built at run time by `__()` are not seen here;
     * ProblemCodes and the permission labels have their own tests.
     *
     * @param  list<SourceFile>  $files
     * @param  list<string>  $viewDirectories  absolute directories of Blade views
     * @return array{used: list<string>, problems: list<string>}
     */
    public static function translationKeys(array $files, array $viewDirectories, string $languageFile): array
    {
        $known = json_decode((string) file_get_contents($languageFile), true);
        $known = is_array($known) ? $known : [];
        $used = [];
        $problems = [];

        $check = function (string $key, string $where) use ($known, &$used, &$problems): void {
            $used[] = $key;

            if (! is_string($known[$key] ?? null) || $known[$key] === '') {
                $problems[] = "{$where} uses the translation key [{$key}], which is not in the language file";
            }
        };

        foreach ($files as $file) {
            foreach ($file->translationCalls() as $call) {
                if ($call['key'] !== null) {
                    $check($call['key'], "{$file->path}:{$call['line']}");
                }
            }

            foreach ($file->constructions('App\\Platform\\Http\\FieldError', 1) as $error) {
                if ($error['literal'] === null) {
                    $problems[] = "{$file->path}:{$error['line']} throws a FieldError with a key that is not a string literal";
                } else {
                    $check($error['literal'], "{$file->path}:{$error['line']}");
                }
            }
        }

        foreach ($viewDirectories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                preg_match_all('/(?:__|trans|trans_choice|@lang)\(\s*([\'"])((?:(?!\1).)+)\1/', (string) file_get_contents($file->getPathname()), $found);

                foreach ($found[2] as $key) {
                    $check($key, $file->getFilename());
                }
            }
        }

        return ['used' => array_values(array_unique($used)), 'problems' => $problems];
    }

    /**
     * Whether the text contains the banned word as a word or as one segment of an identifier, in snake,
     * dot, camel, Pascal or ALL CAPS form (e.g. WORD_id, $wordId, WordController, word.view, isWord).
     * It must not be glued to other lowercase letters before or after. The word is built from two
     * literals so this file never contains it.
     */
    public static function containsBannedWord(string $text): bool
    {
        $word = 'teach'.'er';
        $title = ucfirst($word);
        $upper = strtoupper($word);

        $patterns = [
            // lower or Title case at a word start, ending where a lowercase letter does not continue it.
            '/(?<![A-Za-z])[Tt]'.substr($word, 1).'s?(?![a-z])/',
            // camelCase: the Title-case form after a lowercase letter.
            "/(?<=[a-z]){$title}s?(?![a-z])/",
            // ALL CAPS.
            "/(?<![A-Za-z]){$upper}S?(?![A-Za-z])/",
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scan text files for the banned word (see containsBannedWord).
     *
     * @param  list<string>  $directories  backend-relative (may start `../`) or absolute directories; missing ones are skipped
     * @param  list<string>  $excludePaths
     * @return list<string>
     */
    public static function bannedWord(array $directories, array $excludePaths = []): array
    {
        $problems = [];
        $root = SourceFile::root();

        foreach ($directories as $directory) {
            $base = str_starts_with($directory, '/') ? $directory : $root.'/'.$directory;

            if (! is_dir($base)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                    continue;
                }

                $relative = str_starts_with($file->getPathname(), $root.'/') ? substr($file->getPathname(), strlen($root) + 1) : $file->getPathname();

                if (in_array($relative, $excludePaths, true) || str_contains($relative, '/vendor/') || str_contains($relative, '/node_modules/')) {
                    continue;
                }

                $text = file_get_contents($file->getPathname());

                if ($text !== false && self::containsBannedWord($text)) {
                    $problems[] = "{$relative} contains the banned word; use facilitator";
                }
            }
        }

        return $problems;
    }

    /**
     * A class other modules may read directly because its module is core (ARCHITECTURE 1.2): one under Models\,
     * or an enum at the module's root. The caller checks that the dependency is declared.
     *
     * @param  array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}  $owner
     */
    private static function isReadableCoreClass(string $name, array $owner): bool
    {
        if (($owner['tier'] ?? null) !== ModuleManifest::TIER_CORE) {
            return false;
        }

        $inside = substr($name, strlen($owner['namespace']) + 1);

        return str_starts_with($inside, 'Models\\') || (! str_contains($inside, '\\') && enum_exists($name));
    }

    /** The public website's controllers, which read only through PublicSite (website plan, Global Constraints). */
    public const string PUBLIC_SITE_HTTP = 'App\\Modules\\Website\\Http\\Public';

    /** The one file that may write a leave ledger line (Stage 2 part 2 L2). */
    public const string LEAVE_LEDGER_WRITER = 'app/Modules/Leave/Ledger/LeaveLedgerWriter.php';

    private const string LEAVE_LEDGER_LINE = 'App\\Modules\\Leave\\Models\\LeaveLedgerLine';

    /** Calls that write rows, on the model or a query of it. */
    private const array LEAVE_LEDGER_WRITES = [
        'create', 'forceCreate', 'createQuietly', 'forceCreateQuietly', 'createOrFirst', 'firstOrCreate', 'updateOrCreate',
        'insert', 'insertOrIgnore', 'insertGetId', 'insertUsing', 'insertOrIgnoreUsing', 'upsert', 'make', 'fill', 'save',
    ];

    /**
     * Only LeaveLedgerWriter writes a leave ledger line (plan L2: a balance is the sum of its lines, and every line is
     * written under the staff row lock). Anywhere else under app/ is reported: `new LeaveLedgerLine`, a write called
     * on the model (`LeaveLedgerLine::create`, `::insert`, ...) or on a query of it (`LeaveLedgerLine::query()->insert`),
     * and an insert into the `leave_ledger` table by name (`DB::table('leave_ledger')->insert`, `insert into
     * leave_ledger`). A migration may name the table.
     *
     * @param  list<SourceFile>  $files  every file under app/
     * @return list<string>
     */
    public static function leaveLedgerWriters(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if ($file->path === self::LEAVE_LEDGER_WRITER || self::inMigrations($file)) {
                continue;
            }

            foreach ($file->constructions(self::LEAVE_LEDGER_LINE, 0) as $new) {
                $problems[] = "{$file->path}:{$new['line']} makes a new LeaveLedgerLine; only LeaveLedgerWriter writes the leave ledger";
            }

            foreach ($file->staticCalls() as $call) {
                if ($call['class'] === self::LEAVE_LEDGER_LINE && in_array($call['method'], self::LEAVE_LEDGER_WRITES, true)) {
                    $problems[] = "{$file->path}:{$call['line']} writes with LeaveLedgerLine::{$call['method']}(); only LeaveLedgerWriter writes the leave ledger";
                }
            }

            $namesTable = array_any($file->strings(), fn (string $text): bool => preg_match('/^leave_ledger$/', $text) === 1);
            foreach ($file->chainedCalls() as $call) {
                if (! in_array($call['method'], self::LEAVE_LEDGER_WRITES, true)) {
                    continue;
                }
                if (str_starts_with($call['root'], 'static:'.self::LEAVE_LEDGER_LINE.'::') || ($namesTable && in_array($call['root'], ['static:Illuminate\\Support\\Facades\\DB::table', 'static:DB::table'], true))) {
                    $problems[] = "{$file->path}:{$call['line']} writes the leave ledger with ->{$call['method']}(); only LeaveLedgerWriter writes it";
                }
            }

            foreach ($file->strings() as $text) {
                if (preg_match('/\binsert\s+into\s+"?leave_ledger\b/i', $text) === 1) {
                    $problems[] = "{$file->path} inserts into leave_ledger by name; only LeaveLedgerWriter writes the leave ledger";
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * What a public website controller may not do (website plan W2, "Public reads"): of its own module it uses only
     * Queries\PublicSite, Site\*, its own Http\Public classes, the module's root enums and its Models\ (as types), and
     * in SiteForms.php alone the one Action a visitor writes through, Actions\ReceiveMessage (the public forms, W11;
     * no other Action, and no other controller); and
     * it calls no `::query`, `::find*`, `::where*` and nothing on `DB::`, on any class. So every read a visitor
     * causes goes through PublicSite, whose methods return published rows only. Files outside
     * app/Modules/Website/Http/Public are not checked.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function publicSiteReads(array $files): array
    {
        $module = 'App\\Modules\\Website\\';
        $allowed = fn (string $name, string $path): bool => $name === $module.'Queries\\PublicSite'
            || ($name === $module.'Actions\\ReceiveMessage' && $path === 'app/Modules/Website/Http/Public/SiteForms.php')
            || str_starts_with($name, $module.'Site\\')
            || $name === self::PUBLIC_SITE_HTTP || str_starts_with($name, self::PUBLIC_SITE_HTTP.'\\')
            || str_starts_with($name, $module.'Models\\')
            || (! str_contains(substr($name, strlen($module)), '\\') && enum_exists($name));
        $problems = [];

        foreach ($files as $file) {
            if (! str_starts_with($file->path, 'app/Modules/Website/Http/Public/')) {
                continue;
            }

            foreach ($file->references() as $reference) {
                if (str_starts_with($reference['name'], $module) && ! $allowed($reference['name'], $file->path)) {
                    $problems[] = "{$file->path}:{$reference['line']} uses [{$reference['name']}]; a public page reads through PublicSite";
                }
            }

            foreach ($file->staticCalls() as $call) {
                $method = strtolower($call['method']);
                if (self::last($call['class']) === 'DB' || $method === 'query' || str_starts_with($method, 'find') || str_starts_with($method, 'where')) {
                    $problems[] = "{$file->path}:{$call['line']} calls {$call['class']}::{$call['method']}(); a public page reads through PublicSite";
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}>  $modules
     * @return array{key: string, namespace: string, directory: string, dependsOn: list<string>, tier?: string}|null
     */
    private static function moduleOf(string $name, array $modules): ?array
    {
        foreach ($modules as $module) {
            if (str_starts_with($name, $module['namespace'].'\\')) {
                return $module;
            }
        }

        return null;
    }

    private static function last(string $name): string
    {
        $position = strrpos($name, '\\');

        return $position === false ? $name : substr($name, $position + 1);
    }
}
