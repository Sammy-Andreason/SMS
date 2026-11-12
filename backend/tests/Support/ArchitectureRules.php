<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Modules\ModuleManifest;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\SchoolJob;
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
    private const array IDENTITY_CLASSES = ['UserIdentifier', 'SchoolLogin', 'ContactDirectory'];

    /** @var list<string> */
    private const array OWNER_FUNCTIONS = ['owner_usage_counts', 'support_grants_active'];

    private const string DEFINER_FUNCTIONS_FILE = 'app/Platform/Database/DefinerFunctions.php';

    /**
     * Module descriptors from manifests: the module's namespace and directory come from its provider.
     *
     * @param  list<ModuleManifest>  $manifests
     * @return list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>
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
            ];
        }

        return $modules;
    }

    /**
     * A module imports another only through Contracts\ or Events\, and only if it declares the dependency.
     *
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>  $modules
     * @return list<string>
     */
    public static function moduleImports(array $modules): array
    {
        $problems = [];

        foreach ($modules as $module) {
            foreach (SourceFile::in([$module['directory']]) as $file) {
                $reported = [];

                foreach ($file->references() as $reference) {
                    $other = self::moduleOf($reference['name'], $modules);

                    if ($other === null || $other['key'] === $module['key'] || isset($reported[$reference['name']])) {
                        continue;
                    }

                    $reported[$reference['name']] = true;

                    $inside = substr($reference['name'], strlen($other['namespace']) + 1);
                    $public = in_array(explode('\\', $inside)[0], ['Contracts', 'Events'], true);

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
     * No Eloquent relation across modules: Models\ files may not import another module at all.
     *
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>  $modules
     * @return list<string>
     */
    public static function modelsStayInModule(array $modules): array
    {
        $problems = [];

        foreach ($modules as $module) {
            foreach (SourceFile::in([$module['directory'].'/Models']) as $file) {
                foreach ($file->references() as $reference) {
                    $other = self::moduleOf($reference['name'], $modules);

                    if ($other !== null && $other['key'] !== $module['key']) {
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
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>  $modules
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
     * Http and Livewire code stays thin: no DB facade, no Poster, no other module.
     *
     * @param  list<SourceFile>  $files
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>  $modules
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

            foreach ($modules as $module) {
                if (str_starts_with($file->path, $module['directory'].'/')) {
                    $own = $module['key'];
                }
            }

            foreach ($file->references() as $reference) {
                $short = self::last($reference['name']);
                $other = self::moduleOf($reference['name'], $modules);

                if ($short === 'DB') {
                    $problems[] = "{$file->path}:{$reference['line']} uses the DB facade";
                } elseif (str_ends_with($short, 'Poster')) {
                    $problems[] = "{$file->path}:{$reference['line']} uses [{$reference['name']}]; posting belongs in an Action";
                } elseif ($other !== null && $other['key'] !== $own) {
                    $problems[] = "{$file->path}:{$reference['line']} uses [{$reference['name']}] from module [{$other['key']}]";
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * DB::table, DB::statement and withoutGlobalScope only in Platform and the Queries directories.
     *
     * @param  list<SourceFile>  $files
     * @return list<string>
     */
    public static function rawDatabaseAccess(array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            if (str_starts_with($file->path, 'app/Platform/') || in_array('Queries', explode('/', $file->path), true)) {
                continue;
            }

            foreach ($file->staticCalls() as $call) {
                if (self::last($call['class']) === 'DB' && in_array($call['method'], ['table', 'statement', 'unprepared'], true)) {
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
                if ($reference['name'] === 'Illuminate\Support\Facades\Cache') {
                    $problems[] = "{$file->path}:{$reference['line']} uses the Cache facade in a module";

                    break;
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

            foreach ($file->methodCalls() as $call) {
                if ($call['method'] === 'toDateString' && $call['receiver'] !== null
                    && preg_match('/^(now\(\)|today\(\)|\w+::(now|today)\(\))$/', $call['receiver']) === 1) {
                    $problems[] = "{$file->path}:{$call['line']} calls {$call['receiver']}->toDateString(); use SchoolClock::today()";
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
        $problems = [];

        foreach ($files as $file) {
            $inModules = str_starts_with($file->path, 'app/Modules/');
            $inIdentity = str_starts_with($file->path, 'app/Platform/Identity/');
            $inAuthorisation = str_starts_with($file->path, 'app/Platform/Authorization/');
            $inOwner = str_starts_with($file->path, 'app/Platform/Owner/');

            foreach ($file->references() as $reference) {
                $short = self::last($reference['name']);

                if (! in_array($short, self::IDENTITY_CLASSES, true)) {
                    continue;
                }

                if ($inModules) {
                    $problems[] = "{$file->path}:{$reference['line']} module code uses {$short}";
                } elseif ($short === 'SchoolLogin' && ! $inIdentity && ! $inAuthorisation) {
                    $problems[] = "{$file->path}:{$reference['line']} only Platform\\Identity and Platform\\Authorization may use SchoolLogin";
                } elseif ($short === 'UserIdentifier' && ! $inIdentity) {
                    $problems[] = "{$file->path}:{$reference['line']} only Platform\\Identity may use UserIdentifier";
                }
            }

            if ($file->path === self::DEFINER_FUNCTIONS_FILE) {
                continue; // the allow-list of function names lives here
            }

            // Migrations may name the table (they create it, or point a foreign key at it).
            $inMigrations = str_contains($file->path, '/Database/Migrations/') || str_starts_with($file->path, 'database/migrations/');

            foreach ($file->strings() as $string) {
                if (preg_match('/\bschool_logins\b/', $string) === 1 && ! $inIdentity && ! $inAuthorisation && ! $inMigrations) {
                    $problems[] = "{$file->path} names the school_logins table; only Platform\\Identity and Platform\\Authorization may";
                }

                if (preg_match('/\bidentity_[a-z_]+/', $string) === 1 && ! $inIdentity) {
                    $problems[] = "{$file->path} mentions an identity_* function; only Platform\\Identity may";
                }

                foreach (self::OWNER_FUNCTIONS as $function) {
                    if (str_contains($string, $function) && ! $inOwner) {
                        $problems[] = "{$file->path} mentions {$function}; only Platform\\Owner may";
                    }
                }
            }
        }

        return array_values(array_unique($problems));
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
     * Public properties whose name ends in Id or _id must be #[Locked].
     *
     * @return list<string>
     */
    public static function livewireUnlockedIds(SourceFile $file): array
    {
        $problems = [];

        foreach ($file->publicProperties(Locked::class) as $property) {
            if (! $property['locked'] && (str_ends_with($property['name'], 'Id') || str_ends_with($property['name'], '_id'))) {
                $problems[] = "{$file->path}:{$property['line']} public \${$property['name']} must be #[Locked]";
            }
        }

        return $problems;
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
     * @param  list<array{key: string, namespace: string, directory: string, dependsOn: list<string>}>  $modules
     * @return array{key: string, namespace: string, directory: string, dependsOn: list<string>}|null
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
