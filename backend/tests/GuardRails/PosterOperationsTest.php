<?php

declare(strict_types=1);

use Tests\Fixtures\Modules\FixturePosting\Actions\PostFixtureDocument;
use Tests\Fixtures\Modules\FixturePosting\Actions\ReverseFixtureDocument;
use Tests\Support\ArchitectureRules;
use Tests\Support\Money\Operations;
use Tests\Support\SourceFile;

/*
 * Every Action that calls the Poster has its operation in the money property generator (design 10.2), added in the
 * task that adds the Action (plan, Global Constraints).
 */

it('registers every Action that calls Poster with the property generator', function (): void {
    expect(ArchitectureRules::unregisteredPosterActions(SourceFile::in(['app/Modules']), Operations::actions()))->toBe([]);

    // The fixture module's Actions call the Poster: unregistered (C16 dropped them from the generator), both are
    // reported; registered, neither is.
    $fixtures = SourceFile::in(['tests/Fixtures/Modules/FixturePosting']);
    expect(array_intersect(Operations::actions(), [PostFixtureDocument::class, ReverseFixtureDocument::class]))->toBe([])
        ->and(ArchitectureRules::unregisteredPosterActions($fixtures, [PostFixtureDocument::class, ReverseFixtureDocument::class]))->toBe([])
        ->and(ArchitectureRules::unregisteredPosterActions($fixtures, Operations::actions()))->toBe([
            'tests/Fixtures/Modules/FixturePosting/Actions/PostFixtureDocument.php:12 '.PostFixtureDocument::class.' calls the Poster but has no operation in tests/Support/Money/Operations.php',
            'tests/Fixtures/Modules/FixturePosting/Actions/ReverseFixtureDocument.php:8 '.ReverseFixtureDocument::class.' calls the Poster but has no operation in tests/Support/Money/Operations.php',
        ]);

    // A module's Action that posts through the contract or the class is caught; one that does not, and a non-Action
    // that posts (a recipe's test helper, say), are left alone.
    $caught = ArchitectureRules::unregisteredPosterActions([
        SourceFile::snippet('app/Modules/Fees/Actions/RecordPayment.php', 'namespace App\Modules\Fees\Actions; use App\Modules\Ledger\Contracts\Poster; final class RecordPayment { function __construct(private Poster $poster) {} }'),
        SourceFile::snippet('app/Modules/Fees/Actions/VoidPayment.php', 'namespace App\Modules\Fees\Actions; final class VoidPayment { function f(\App\Modules\Ledger\Posting\LedgerPoster $p) {} }'),
        SourceFile::snippet('app/Modules/Fees/Actions/SaveFeeHead.php', 'namespace App\Modules\Fees\Actions; final class SaveFeeHead {}'),
        SourceFile::snippet('app/Modules/Fees/Support/Helper.php', 'namespace App\Modules\Fees\Support; use App\Modules\Ledger\Contracts\Poster; final class Helper { function __construct(private Poster $poster) {} }'),
    ], ['App\Modules\Fees\Actions\VoidPayment']);
    expect($caught)->toBe(['app/Modules/Fees/Actions/RecordPayment.php:1 App\Modules\Fees\Actions\RecordPayment calls the Poster but has no operation in tests/Support/Money/Operations.php']);
});
