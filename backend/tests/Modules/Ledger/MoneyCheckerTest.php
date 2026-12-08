<?php

declare(strict_types=1);

use App\Modules\Banking\Models\BankMatch;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Money\LedgerChecker;

/*
 * The money property's checker reads apart what the database already refuses (plan G5): no bank statement line and no
 * journal line is matched beyond its amount. The random run makes no matches (statement import and matching post
 * nothing and are not operations of design 10.2), so the read is exercised here, on a match within its lines and on
 * an over-match written past the triggers.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('finds no over-matched line in a match within its lines, and finds one written past the triggers', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('runs on the owner connection, in a transaction of its own that is rolled back');
    $before = [];
    $found = [];

    asOwnerPastTriggers([['bank_matches', 'user']], function (Closure $disableTriggers) use (&$before, &$found): void {
        $school = School::factory()->create();
        booksOf($school);
        // A statement line of Nu. 1,000 matched to a journal line of Nu. 1,000 (BankMatchFactory makes both).
        $match = BankMatch::factory()->create();
        $before = LedgerChecker::matchProblems();

        $disableTriggers();
        DB::connection('pgsql_owner')->update('update bank_matches set amount = amount + 100 where id = ?', [$match->id]);
        $found = LedgerChecker::matchProblems();
    });

    expect($before)->toBe([])
        ->and($found)->toHaveCount(2)
        ->and($found[0])->toEndWith('of 100000 is matched 100100.')
        ->and($found[1])->toStartWith('Journal line ')
        ->and($found[1])->toEndWith('of 100000 is matched 100100.');
});
