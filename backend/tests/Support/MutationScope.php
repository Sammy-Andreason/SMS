<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The namespaces the mutation job mutates (`composer mutate`, through bin/mutate.php; the CI `mutation` job). Every
 * covered mutant in them must be killed (`--min=100`). Only covered lines are mutated (`--covered-only`): line
 * coverage never counts a constant's value or a `match (true) {` opener as run, so their mutants could never be
 * tested. The price: a line no test runs makes no mutant either. A truly equivalent mutant is ignored only by a
 * `// @pest-mutate-ignore: <Mutator>` comment on its line (the plugin reads every word after the colon as a
 * mutator name), with the written reason in the comment above. Later tasks widen the list (B4, B5, C5a, C7a,
 * C16); MutationScopeTest checks the job runs exactly this list.
 */
final class MutationScope
{
    /** @var list<string> */
    public const array NAMESPACES = [
        'App\Platform\Money',
    ];

    /**
     * What bin/mutate.php gives Pest: mutate the covered lines of the scope's directories, in parallel, and fail
     * below a score of 100 (one surviving mutant).
     *
     * @return list<string>
     */
    public static function pestArguments(): array
    {
        return [
            '--mutate',
            '--parallel',
            '--min=100',
            '--covered-only',
            '--path='.implode(',', array_map(self::path(...), self::NAMESPACES)),
        ];
    }

    /** The directory of a namespace under the `App\` PSR-4 root, relative to backend/, as `--path` takes it. */
    public static function path(string $namespace): string
    {
        return 'app/'.str_replace('\\', '/', substr($namespace, strlen('App\\')));
    }
}
