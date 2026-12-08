<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Support\LedgerCloseChecks;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Http\FieldError;
use App\Platform\Numbering\Numbering;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\BillRace;
use Tests\Support\LedgerChart;
use Tests\Support\ManualJournals;
use Tests\Support\RaceHolder;

/*
 * A month close racing a posting (Review Focus 4; plan G4, M13), on two real connections. A posting holds its month FOR
 * SHARE until it commits (PeriodLock, B4); the close takes the month FOR UPDATE, then runs its checklist. So the posting
 * either commits before the close, and the close's checks see it, or it waits for the close and is refused after it:
 * never a journal in a closed month. The same holds for a reopen of the month before, which the close reads FOR SHARE.
 */

beforeEach(function (): void {
    // 1 December: November has ended, so it may close (a month closes only after its last day).
    Carbon::setTestNow('2026-12-01 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** @return array<string, string> the holder's ids and the period's */
function closeRaceIds(FiscalPeriod $period): array
{
    return [
        'period' => $period->id, 'year' => $period->fiscal_year_id,
        'journal' => (string) Str::uuid7(), 'source' => (string) Str::uuid7(), 'counter' => (string) Str::uuid7(),
        'first' => (string) Str::uuid7(), 'second' => (string) Str::uuid7(), 'event' => (string) Str::uuid7(),
    ];
}

it('close racing a posting leaves no journal in a closed month', function (): void {
    BillRace::run(function (BillRace $r): void {
        $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();

        // 1. The posting first: it holds November FOR SHARE (as the Poster does), numbers its journal and writes it
        // (posted a moment before the test clock, which the close's event is stamped by), then commits a second later. The close waits for it, and its checks see the journal: posted while open.
        $holder = RaceHolder::start('ledger_close_posting_holder', <<<'PHP'
            $pdo->prepare('select id from fiscal_periods where id = ? for share')->execute([$c['period']]);
            $next = $pdo->prepare($c['next']);
            $next->execute([$c['counter'], $c['school'], 'journal', '2026']);
            $seq = (int) $next->fetchColumn();
            $pdo->prepare("insert into journals (id, school_id, journal_no, journal_seq, entry_date, fiscal_year_id, fiscal_period_id, kind, description, source_type, source_id, source_event, total_amount, posted_at, payload_hash, created_at, updated_at) values (?, ?, ?, ?, '2026-11-15', ?, ?, 'normal', 'Race', 'tests.race', ?, 'recorded', 90000, ?, 'hash', now(), now())")
                ->execute([$c['journal'], $c['school'], 'JV-2026-'.str_pad((string) $seq, 6, '0', STR_PAD_LEFT), $seq, $c['year'], $c['period'], $c['source'], $c['at']]);
            $line = $pdo->prepare('insert into journal_lines (id, school_id, journal_id, line_no, account_id, debit_amount, credit_amount, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, now(), now())');
            $line->execute([$c['first'], $c['school'], $c['journal'], 1, $c['expense'], 90000, 0]);
            $line->execute([$c['second'], $c['school'], $c['journal'], 2, $c['bank'], 0, 90000]);
            echo 'posted';
            PHP, ['school' => $r->school->id, 'next' => Numbering::NEXT, 'at' => Carbon::now()->subSecond()->toIso8601String(), 'expense' => LedgerChart::account('5120')->id, 'bank' => LedgerChart::account('1100')->id] + closeRaceIds($november));

        $started = microtime(true);
        $closed = app(ClosePeriod::class)->handle($november);
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('posted')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($closed->status)->toBe(PeriodStatus::Closed)
            ->and(Journal::query()->where('fiscal_period_id', $november->id)->count())->toBe(1)
            // The journal's posting is before the close event: the books' own check finds nothing posted while closed.
            ->and(app(LedgerVerifier::class)->run($november)->passed())->toBeTrue();

        // 2. The close first (the other process closes December, as PeriodTransition would, and holds it a second):
        // a manual journal dated in December waits for it at its share lock and is refused once it commits.
        $december = FiscalPeriod::query()->where('starts_on', '2026-12-01')->sole();
        Carbon::setTestNow('2026-12-05 10:00:00');
        $late = ManualJournals::stationery('2026-12-01', description: 'December rent');
        $closer = RaceHolder::start('ledger_close_closer_holder', <<<'PHP'
            $pdo->prepare('select id from fiscal_periods where id = ? for update')->execute([$c['period']]);
            $pdo->prepare("update fiscal_periods set status = 'closed', closed_at = now(), closed_by_user_id = ?, updated_at = now() where id = ?")->execute([$c['user'], $c['period']]);
            $pdo->prepare("insert into ledger_period_events (id, school_id, fiscal_period_id, action, by_user_id, at, created_at, updated_at) values (?, ?, ?, 'closed', ?, clock_timestamp(), now(), now())")
                ->execute([$c['event'], $c['school'], $c['period'], $c['user']]);
            echo 'closed';
            PHP, ['school' => $r->school->id, 'user' => $r->other->id] + closeRaceIds($december));

        $started = microtime(true);
        $refused = refusedWith(fn () => app(PostManualJournal::class)->handle($late));
        $waited = microtime(true) - $started;

        expect($closer->output())->toBe('closed')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('entry_date|ledger.period_closed')
            ->and(Journal::query()->where('fiscal_period_id', $december->id)->count())->toBe(0);
    });
});

it('a close waits for a reopen of the month before, and is refused once it commits', function (): void {
    BillRace::run(function (BillRace $r): void {
        $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();
        $december = FiscalPeriod::query()->where('starts_on', '2026-12-01')->sole();
        // January 2027: December has ended too.
        Carbon::setTestNow('2027-01-05 10:00:00');
        app(ClosePeriod::class)->handle($november);

        // The principal's reopen of November, under way on the other connection: November FOR UPDATE, moved, held.
        $holder = RaceHolder::start('ledger_close_reopen_holder', <<<'PHP'
            $pdo->prepare('select id from fiscal_periods where id = ? for update')->execute([$c['period']]);
            $pdo->prepare("update fiscal_periods set status = 'open', closed_at = null, closed_by_user_id = null, updated_at = now() where id = ?")->execute([$c['period']]);
            $pdo->prepare("insert into ledger_period_events (id, school_id, fiscal_period_id, action, reason, by_user_id, at, created_at, updated_at) values (?, ?, ?, 'reopened', 'A late receipt', ?, clock_timestamp(), now(), now())")
                ->execute([$c['event'], $c['school'], $c['period'], $c['user']]);
            echo 'reopened';
            PHP, ['school' => $r->school->id, 'user' => $r->principal->id] + closeRaceIds($november));

        $started = microtime(true);
        $refused = refusedWith(fn () => app(ClosePeriod::class)->handle($december));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('reopened')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('form|ledger.close.blocked')
            ->and($december->fresh()?->status)->toBe(PeriodStatus::Open)
            ->and(LedgerPeriodEvent::query()->where('action', PeriodAction::Closed)->count())->toBe(1);
    });
});

it('the close\'s checklist sees a draft committed while the close waited for its lock', function (): void {
    BillRace::run(function (BillRace $r): void {
        $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();

        // The other process holds November FOR SHARE (as a posting would) and saves a manual journal draft dated in it,
        // committing a second later. The close waits at its FOR UPDATE; its checklist, run after the lock, sees the
        // draft and blocks. A checklist run before the lock would have read nothing waiting and closed November.
        $holder = RaceHolder::start('ledger_close_draft_holder', <<<'PHP'
            $pdo->prepare('select id from fiscal_periods where id = ? for share')->execute([$c['period']]);
            $pdo->prepare("insert into journal_drafts (id, school_id, entry_date, description, total_amount, status, created_at, updated_at) values (?, ?, '2026-11-20', 'Late draft', 100000, 'draft', now(), now())")
                ->execute([$c['journal'], $c['school']]);
            echo 'saved';
            PHP, ['school' => $r->school->id] + closeRaceIds($november));

        $started = microtime(true);
        $refused = null;
        try {
            app(ClosePeriod::class)->handle($november);
        } catch (FieldError $e) {
            $refused = [$e->field.'|'.$e->messageKey, $e->replace['checks'] ?? null];
        }
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('saved')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe(['form|ledger.close.blocked', (string) __('ledger.close.check.'.LedgerCloseChecks::NO_DRAFTS)])
            ->and($november->fresh()?->status)->toBe(PeriodStatus::Open);
    });
});
