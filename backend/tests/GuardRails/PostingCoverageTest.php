<?php

declare(strict_types=1);

use App\Modules\Ledger\Posting\LedgerPoster;
use Tests\Support\ArchitectureRules;
use Tests\Support\Money\Operations;
use Tests\Support\SourceFile;

/*
 * Posting coverage (design 10.4): every posting recipe, each public static method of a class under
 * app/Modules/<Module>/Posting, has a worked-example test the accountant can read (tests/Modules/<Module>/Posting) and
 * an operation in the money property generator that reaches it (through the Action it names, PosterOperationsTest's
 * registry), so the property run can post every recipe (C16). Static on both halves (review M3): an example need assert
 * nothing, and a call on a branch the generator never draws counts as reached. The dynamic backstop is
 * MoneyPropertyTest's every-operation-done rule; this test is no proof that a recipe was posted.
 */

it('gives every posting recipe a worked-example test and a generator operation', function (): void {
    $modules = SourceFile::cached(['app/Modules']);
    // Only the worked-example directories are parsed (every test file's tree would weigh on the guard rails' memory).
    $examples = SourceFile::cached(array_map(fn (string $directory): string => substr($directory, strlen(SourceFile::root()) + 1), glob(SourceFile::root().'/tests/Modules/*/Posting', GLOB_ONLYDIR) ?: []));

    expect(ArchitectureRules::uncoveredPostingRecipes($modules, $examples, Operations::actions()))->toBe([])
        // The one class of a Posting directory with no recipe is the Poster itself, which every operation posts through.
        ->and(array_values(array_map(fn (SourceFile $file): ?string => $file->className(), array_filter(ArchitectureRules::postingFiles($modules), fn (SourceFile $file): bool => $file->publicStaticMethods() === []))))->toBe([LedgerPoster::class]);
});

it('reports a recipe with no worked example, and one no registered Action reaches', function (): void {
    $modules = [
        SourceFile::snippet('app/Modules/Fees/Posting/Shared.php', 'namespace App\Modules\Fees\Posting; final class Shared { public static function request() {} private static function helper() {} }'),
        SourceFile::snippet('app/Modules/Fees/Posting/Recipe.php', 'namespace App\Modules\Fees\Posting; final class Recipe { public static function request() { return self::of(); } public static function of() { return Shared::request(); } public function notARecipe() {} }'),
        SourceFile::snippet('app/Modules/Fees/Posting/Orphan.php', 'namespace App\Modules\Fees\Posting; final class Orphan { public static function request() {} }'),
        SourceFile::snippet('app/Modules/Fees/Actions/PostIt.php', 'namespace App\Modules\Fees\Actions; use App\Modules\Fees\Posting\Recipe; final class PostIt { function handle() { Recipe::request(); } }'),
        SourceFile::snippet('app/Modules/Fees/Actions/PostOrphan.php', 'namespace App\Modules\Fees\Actions; use App\Modules\Fees\Posting\Orphan; final class PostOrphan { function handle() { Orphan::request(); } }'),
        // Neither a recipe (not in Posting) nor an Action (not in Actions), though it posts and is registered.
        SourceFile::snippet('app/Modules/Fees/Support/Helper.php', 'namespace App\Modules\Fees\Support; use App\Modules\Fees\Posting\Orphan; final class Helper { public static function make() { Orphan::request(); } }'),
    ];
    $examples = [SourceFile::snippet('tests/Modules/Fees/Posting/RecipeTest.php', 'use App\Modules\Fees\Posting\Recipe; use App\Modules\Fees\Posting\Shared; use App\Modules\Fees\Posting\Orphan; Recipe::request(); Recipe::of(); Shared::request(); Orphan::request();')];

    // PostIt reaches request(), which reaches of() through self::, which reaches Shared::request(): all covered. The
    // orphan's only Action is not registered, and the helper that reaches it is no Action.
    expect(ArchitectureRules::uncoveredPostingRecipes($modules, $examples, ['App\Modules\Fees\Actions\PostIt', 'App\Modules\Fees\Support\Helper']))->toBe([
        'app/Modules/Fees/Posting/Orphan.php App\Modules\Fees\Posting\Orphan::request is reached by no Action of an operation in tests/Support/Money/Operations.php',
    ])
        // With no worked example of Shared::request() or Recipe::of(), each is reported, though reached.
        ->and(ArchitectureRules::uncoveredPostingRecipes($modules, [SourceFile::snippet('tests/Modules/Fees/Posting/RecipeTest.php', 'use App\Modules\Fees\Posting\Recipe; Recipe::request();')], ['App\Modules\Fees\Actions\PostIt', 'App\Modules\Fees\Actions\PostOrphan']))->toBe([
            'app/Modules/Fees/Posting/Shared.php App\Modules\Fees\Posting\Shared::request has no worked-example test in tests/Modules/*/Posting',
            'app/Modules/Fees/Posting/Recipe.php App\Modules\Fees\Posting\Recipe::of has no worked-example test in tests/Modules/*/Posting',
            'app/Modules/Fees/Posting/Orphan.php App\Modules\Fees\Posting\Orphan::request has no worked-example test in tests/Modules/*/Posting',
        ]);
});
