<?php

declare(strict_types=1);

namespace Tests\Support;

use Pest\Support\Coverage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SimpleXMLElement;
use SplFileInfo;

/**
 * The namespaces the mutation job mutates (`composer mutate`, through bin/mutate.php; the CI `mutation` job). Every
 * covered mutant in them must be killed (`--min=100`). Only covered lines are mutated (`--covered-only`): line
 * coverage never counts a constant's value or a `match (true) {` opener as run, so their mutants could never be
 * tested. A whole file no test runs would then make no mutant at all, so bin/mutate.php also fails the run on a
 * file in scope that no test executed (unexecutedFiles). A truly equivalent mutant is ignored only by a
 * `// @pest-mutate-ignore: <Mutator>` comment on its line (the plugin reads every word after the colon as a
 * mutator name), with the written reason in the comment above. Later tasks widen the list (B4, B5, C5a, C7a, C16).
 */
final class MutationScope
{
    /** @var list<string> */
    public const array NAMESPACES = [
        'App\Platform\Money',
        'App\Modules\Fees\Calculation',
        'App\Modules\Fees\Posting',
        'App\Modules\Ledger\Calculation',
        'App\Modules\Ledger\Posting',
        'App\Modules\Ledger\Verify',
    ];

    /**
     * What bin/mutate.php gives Pest: mutate the covered lines of the scope's directories, in parallel, and fail
     * below a score of 100 (one surviving mutant); and write the first run's coverage as Clover to $clover too. The
     * parallel workers get 1 GB of memory.
     * Asking for a coverage report stops the plugin adding its own, so its PHP report is named here as well.
     *
     * @return list<string>
     */
    public static function pestArguments(string $clover): array
    {
        return [
            '--mutate',
            '--parallel',
            '--min=100',
            '--covered-only',
            '--path='.implode(',', array_map(self::path(...), self::NAMESPACES)),
            '--coverage-php='.Coverage::getPath(),
            '--coverage-clover='.$clover,
            // Each worker runs the whole suite under coverage; the architecture tests' parse of every file outgrew
            // the CLI's 512 MB there at C6 (the plain runs stay well inside it), so the workers get what `analyse` has.
            // One argument: paratest splits the option's value as a shell would (each quoted word is one argument to
            // the worker's PHP), and bin/mutate.php quotes the whole option once more for passthru().
            "--passthru-php='-d' 'memory_limit=1G'",
        ];
    }

    /** The directories, under app/Modules/<Module>/, where money is worked out, posted or checked: always in scope. */
    private const array MONEY_DIRECTORIES = ['Posting', 'Calculation', 'Verify'];

    /**
     * The namespaces of $directories (relative to backend/; by default every app/Modules/<Module>/Posting, Calculation
     * and Verify there is) that are not in NAMESPACES, sorted.
     *
     * @param  list<string>|null  $directories
     * @return list<string>
     */
    public static function missingMoneyDirectories(?array $directories = null): array
    {
        $directories ??= array_map(
            fn (string $path): string => substr($path, strlen(self::root()) + 1),
            glob(self::root().'/app/Modules/*/{'.implode(',', self::MONEY_DIRECTORIES).'}', GLOB_BRACE | GLOB_ONLYDIR) ?: [],
        );

        $missing = [];
        foreach ($directories as $directory) {
            $namespace = 'App\\'.str_replace('/', '\\', substr($directory, strlen('app/')));
            if (! in_array($namespace, self::NAMESPACES, true)) {
                $missing[] = $namespace;
            }
        }
        sort($missing);

        return $missing;
    }

    /** The directory of a namespace under the `App\` PSR-4 root, relative to backend/, as `--path` takes it. */
    public static function path(string $namespace): string
    {
        return 'app/'.str_replace('\\', '/', substr($namespace, strlen('App\\')));
    }

    /** backend/, without the app: bin/mutate.php runs this with no container booted. */
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * The PHP files of a namespace's directory, relative to backend/, sorted.
     *
     * @return list<string>
     */
    public static function classFiles(string $namespace): array
    {
        $directory = self::root().'/'.self::path($namespace);
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen(self::root()) + 1);
            }
        }
        sort($files);

        return $files;
    }

    /**
     * The files in scope that the Clover report shows no test executing: not in it, or none of their statements run.
     *
     * @return list<string>
     */
    public static function unexecutedFiles(string $cloverXml): array
    {
        $hits = [];
        foreach ((new SimpleXMLElement($cloverXml))->xpath('//file') ?: [] as $file) {
            $counts = array_map(fn (SimpleXMLElement $line): int => (int) $line['count'], $file->xpath('line[@type="stmt"]') ?: []);
            $hits[(string) $file['name']] = array_sum($counts);
        }

        $files = array_merge(...array_map(self::classFiles(...), self::NAMESPACES));

        return array_values(array_filter($files, fn (string $file): bool => ($hits[self::root().'/'.$file] ?? 0) === 0));
    }
}
