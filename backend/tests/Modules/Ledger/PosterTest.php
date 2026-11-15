<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Database\NotInTransaction;
use App\Platform\Database\Violation;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * The Poster (ARCHITECTURE 4.3, design 5.1): the only way money reaches the books. Each call runs inside the
 * transaction an Action would hold (Postings::post opens one); the test's wrapper is the baseline.
 */

/**
 * A school with its books and an accountant signed in.
 *
 * @return array{School, FiscalPeriod, FiscalPeriod, User}
 */
function posterBooks(): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    [$january, $february] = booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return [$school, $january, $february, $accountant];
}

/** How many journal numbers the school's journal counter has handed out for $year. */
function journalNumbersTaken(string $year): int
{
    $next = DB::table('document_counters')->where('counter_key', 'journal')->where('scope', $year)->value('next_value');

    return is_int($next) ? $next - 1 : 0;
}

it('post outside a transaction throws', function (): void {
    posterBooks();
    $request = Postings::charge((string) Str::uuid7(), 100);

    expect(fn () => app(Poster::class)->post($request))->toThrow(NotInTransaction::class, 'Poster::post() runs only inside the transaction');

    $posted = Postings::post($request);
    expect(fn () => app(Poster::class)->reverse($posted, null, 'Entered twice', 'voided'))->toThrow(NotInTransaction::class, 'Poster::reverse() runs only inside the transaction')
        ->and(Journal::query()->count())->toBe(1)
        ->and(journalNumbersTaken('2027'))->toBe(1);
});

it('writes the journal and its lines as the request gives them', function (): void {
    [, $january, , $accountant] = posterBooks();
    $student = (string) Str::uuid7();
    $request = Postings::request([
        Postings::line('1100', Side::Debit, 1_000_000, memo: 'mBoB 12345'),
        Postings::line('fees.receivable', Side::Credit, 600_000, $student, 'January tuition'),
        Postings::line('fees.advance', Side::Credit, 400_000, $student),
    ], '2027-01-20', description: 'Payment RCT-2027-000001');

    $ref = Postings::post($request);
    $journal = Journal::query()->sole();

    expect($ref->id)->toBe($journal->id)
        ->and($ref->journalNo)->toBe('JV-2027-000001')
        ->and($ref->entryDate->toDateString())->toBe('2027-01-20')
        ->and($journal->journal_no)->toBe('JV-2027-000001')
        ->and($journal->entry_date->toDateString())->toBe('2027-01-20')
        ->and($journal->fiscal_period_id)->toBe($january->id)
        ->and($journal->fiscal_year_id)->toBe($january->fiscal_year_id)
        ->and($journal->kind)->toBe(JournalKind::Normal)
        ->and($journal->description)->toBe('Payment RCT-2027-000001')
        ->and([$journal->source_type, $journal->source_id, $journal->source_event])->toBe(['tests.source', $request->sourceId, 'recorded'])
        ->and($journal->reverses_journal_id)->toBeNull()
        ->and($journal->total_amount->chhetrum)->toBe(1_000_000)
        ->and($journal->posted_at)->not->toBeNull()
        ->and($journal->posted_by_user_id)->toBe($accountant->id)
        ->and($journal->payload_hash)->toBe($request->payloadHash());

    $lines = array_map(fn (JournalLine $line): array => [
        $line->line_no, $line->account()->firstOrFail()->code, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum,
        $line->party_kind, $line->party_id, $line->memo,
    ], $journal->lines()->get()->all());

    expect($lines)->toBe([
        [1, '1100', 1_000_000, 0, null, null, 'mBoB 12345'],
        [2, '1200', 0, 600_000, PartyKind::Student, $student, 'January tuition'],
        [3, '2100', 0, 400_000, PartyKind::Student, $student, null],
    ]);
});

it('posts with no one signed in, as a job does', function (): void {
    [$school] = posterBooks();
    app()->forgetInstance(AccessContext::class);
    ActsInSchool::as($school);

    Postings::post(Postings::charge((string) Str::uuid7(), 100));

    expect(Journal::query()->sole()->posted_by_user_id)->toBeNull();
});

it('posting the same source twice returns the same journal', function (): void {
    posterBooks();
    $request = Postings::charge((string) Str::uuid7(), 1_400_000);

    $first = Postings::post($request);
    // A retry: the same source and payload, whatever its wording.
    $again = Postings::post(new PostingRequest($request->entryDate, 'Worded otherwise', $request->sourceType, $request->sourceId, $request->sourceEvent, $request->lines));

    expect($again)->toEqual($first)
        ->and(Journal::query()->count())->toBe(1)
        ->and(JournalLine::query()->count())->toBe(2)
        // The replay took no number: the next journal is the next number.
        ->and(Postings::post(Postings::charge((string) Str::uuid7(), 100))->journalNo)->toBe('JV-2027-000002');
});

it('same key with a different payload throws', function (): void {
    posterBooks();
    $student = (string) Str::uuid7();
    $request = Postings::charge($student, 1_400_000);
    Postings::post($request);

    $with = fn (array $lines, ?string $date = null, ?PostingKind $kind = null): PostingRequest => new PostingRequest(
        CarbonImmutable::parse($date ?? '2027-01-15'), 'A test posting', 'tests.source', $request->sourceId, 'recorded', array_values(array_filter($lines, fn (mixed $line): bool => $line instanceof PostingLine)), $kind ?? PostingKind::Normal,
    );
    $receivable = fn (int $amount, ?string $party = null, ?string $memo = null): PostingLine => Postings::line('fees.receivable', Side::Debit, $amount, $party ?? $student, $memo);
    $tuition = Postings::line('4010', Side::Credit, 1_400_000);

    $changed = [
        'amount' => $with([$receivable(1_300_000), Postings::line('4010', Side::Credit, 1_300_000)]),
        'date' => $with([$receivable(1_400_000), $tuition], '2027-01-16'),
        'kind' => $with([$receivable(1_400_000), $tuition], kind: PostingKind::Opening),
        'party' => $with([$receivable(1_400_000, (string) Str::uuid7()), $tuition]),
        'memo' => $with([$receivable(1_400_000, memo: 'Changed'), $tuition]),
        'account' => $with([$receivable(1_400_000), Postings::line('4020', Side::Credit, 1_400_000)]),
        'account by id' => $with([new PostingLine(AccountRef::id(LedgerChart::account('1200')->id), Side::Debit, Money::chhetrum(1_400_000), new PartyRef(PartyKind::Student, $student)), $tuition]),
        'side' => $with([$tuition, Postings::line('fees.receivable', Side::Debit, 1_400_000, $student)]),
    ];

    foreach ($changed as $what => $other) {
        expect(refusedWith(fn () => Postings::post($other)))->toBe('form|ledger.source_conflict', $what);
    }

    expect(Journal::query()->count())->toBe(1)
        ->and(journalNumbersTaken('2027'))->toBe(1);
});

it('a rolled-back posting consumes no number', function (): void {
    posterBooks();

    try {
        DB::transaction(function (): void {
            app(Poster::class)->post(Postings::charge((string) Str::uuid7(), 100));

            throw new RuntimeException('The document failed after its posting');
        });
    } catch (RuntimeException) {
    }

    expect(Journal::query()->count())->toBe(0)
        ->and(journalNumbersTaken('2027'))->toBe(0)
        ->and(Postings::post(Postings::charge((string) Str::uuid7(), 100))->journalNo)->toBe('JV-2027-000001');
});

it('checks two postings in one transaction, each at its own call', function (): void {
    [, $january] = posterBooks();

    // Two good postings in one transaction: the check is deferred again after the first, so the second's journal
    // row can be written before its lines.
    DB::transaction(function (): void {
        app(Poster::class)->post(Postings::charge((string) Str::uuid7(), 100));
        app(Poster::class)->post(Postings::charge((string) Str::uuid7(), 200));
        runDeferredChecks();
    });
    expect(Journal::query()->count())->toBe(2);

    // An unbalanced request fails inside its own call, not at commit.
    expectViolation(fn () => app(Poster::class)->post(Postings::request([
        Postings::line('1010', Side::Debit, 100),
        Postings::line('4090', Side::Credit, 90),
    ])), 'journal_lines_sum');

    // After a good posting, a bad journal written by other means waits for commit (deferred again), and the next
    // posting's call checks it: refused there, not at commit.
    expectViolation(function () use ($january): void {
        app(Poster::class)->post(Postings::charge((string) Str::uuid7(), 100));
        Journal::factory()->forPeriod($january)->create();
        app(Poster::class)->post(Postings::charge((string) Str::uuid7(), 100));
    }, 'journal_lines_sum_count');

    expect(Journal::query()->count())->toBe(2);
});

it('refuses an empty or one-sided posting', function (): void {
    posterBooks();

    foreach ([
        'no line' => [],
        'debits only' => [Postings::line('1010', Side::Debit, 100), Postings::line('1100', Side::Debit, 100)],
        'credits only' => [Postings::line('4010', Side::Credit, 100), Postings::line('4090', Side::Credit, 100)],
    ] as $what => $lines) {
        expect(refusedWith(fn () => Postings::post(Postings::request($lines))))->toBe('form|ledger.posting_one_sided', $what);
    }

    expect(fn () => Postings::line('1010', Side::Debit, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Postings::line('1010', Side::Debit, -100))->toThrow(InvalidArgumentException::class)
        ->and(Journal::query()->count())->toBe(0)
        ->and(journalNumbersTaken('2027'))->toBe(0);
});

it('locks the month before it takes the journal number', function (): void {
    posterBooks();
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    Postings::post(Postings::charge((string) Str::uuid7(), 100));

    $periodLock = array_key_first(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'from "fiscal_periods"') && str_contains($sql, 'for share')));
    $counter = array_key_first(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'document_counters')));
    $journal = array_key_first(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'insert into "journals"')));

    expect($periodLock)->toBeInt()
        ->and($counter)->toBeGreaterThan((int) $periodLock)
        ->and($journal)->toBeGreaterThan((int) $counter);
});

/*
 * The reverse of B3's race, on two real connections: this side's Poster holds January FOR SHARE in an open
 * transaction; the other process's close (FOR UPDATE, as PeriodTransition takes it) waits for it, then closes once
 * the posting commits. The posting is in the books; the next one into January is refused.
 */
it('a close waits for a posting in progress, then closes', function (): void {
    $school = null;
    $closer = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        ActsInSchool::as($school);
        app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));
        $january = FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail();
        [$debit, $credit] = [LedgerAccount::factory()->create(), LedgerAccount::factory()->create()];
        $request = fn (): PostingRequest => Postings::request([
            new PostingLine(AccountRef::id($debit->id), Side::Debit, Money::chhetrum(100)),
            new PostingLine(AccountRef::id($credit->id), Side::Credit, Money::chhetrum(100)),
        ]);

        DB::beginTransaction();
        app(Poster::class)->post($request());

        $closer = RaceHolder::startBlocked('ledger_close_race_closer', <<<'PHP'
            $pdo->prepare('select id from fiscal_periods where id = ? for update')->execute([$c['period']]);
            $pdo->prepare("update fiscal_periods set status = 'closed', closed_at = now(), closed_by_user_id = ? where id = ?")
                ->execute([$c['user'], $c['period']]);
            echo 'closed';
            PHP, ['school' => $school->id, 'period' => $january->id, 'user' => $user->id]);

        // The close is waiting on the posting's share lock, and January is still open to this transaction.
        expect($january->fresh()?->status)->toBe(PeriodStatus::Open);
        DB::commit();

        expect($closer->output())->toBe('closed')
            ->and($january->fresh()?->status)->toBe(PeriodStatus::Closed)
            ->and(Journal::query()->count())->toBe(1)
            ->and(refusedWith(fn () => Postings::post($request())))->toBe('entry_date|ledger.period_closed');
    } finally {
        $closer?->close();
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        RaceConnection::close(null, fn () => null);
        if ($school instanceof School) {
            ActsInSchool::purgeAudit($school);
            ActsInSchool::purgeFacts($school, ['journal_lines', 'journals', 'document_counters', 'fiscal_periods', 'fiscal_years', 'ledger_accounts']);
        }
        isset($user) && $user->delete();
    }
});

it('numbers journals per financial year with the journal format', function (): void {
    posterBooks();
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2028-01-01'));

    $numbers = [
        Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-12-31'))->journalNo,
        Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-01'))->journalNo,
        Postings::post(Postings::charge((string) Str::uuid7(), 100, '2028-01-01'))->journalNo,
    ];

    // The school's own pattern, from the next number on.
    SchoolSetting::query()->create(['key' => 'ledger.journal.format', 'value' => 'J/{FY}/{0000}']);
    app(Settings::class)->forget();
    $numbers[] = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-06-01'))->journalNo;

    expect($numbers)->toBe(['JV-2027-000001', 'JV-2027-000002', 'JV-2028-000001', 'J/2027/0003']);
});

it('refuses a posting with a missing mapping', function (): void {
    posterBooks();
    $request = fn (string $key): PostingRequest => Postings::request([
        Postings::line($key, Side::Debit, 100, (string) Str::uuid7()),
        Postings::line('4010', Side::Credit, 100),
    ]);

    expect(refusedWith(fn () => Postings::post($request('fees.unknown'))))->toBe('form|ledger.mapping_missing');

    // A mapping whose account is archived is no mapping to post to.
    LedgerChart::account('1200')->forceFill(['archived_at' => now()])->save();
    expect(refusedWith(fn () => Postings::post($request('fees.receivable'))))->toBe('form|ledger.mapping_missing')
        ->and(Journal::query()->count())->toBe(0)
        ->and(journalNumbersTaken('2027'))->toBe(0);
});

it('refuses a posting dated in a closed month as a field error on the date', function (): void {
    [$school, $january, , $accountant] = posterBooks();
    app(ClosePeriod::class)->handle($january);

    $refused = null;
    try {
        Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-31'));
    } catch (PostingRefused $e) {
        $refused = $e;
    }

    expect($refused)->toBeInstanceOf(PostingRefused::class)
        ->and([$refused?->field, $refused?->messageKey])->toBe(['entry_date', 'ledger.period_closed'])
        // A date the books have no month for, before or after them, is refused the same way.
        ->and(refusedWith(fn () => Postings::post(Postings::charge((string) Str::uuid7(), 100, '2026-12-31'))))->toBe('entry_date|ledger.period_closed')
        ->and(refusedWith(fn () => Postings::post(Postings::charge((string) Str::uuid7(), 100, '2028-01-01'))))->toBe('entry_date|ledger.period_closed')
        ->and(journalNumbersTaken('2027'))->toBe(0)
        // The next month is open.
        ->and(Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-02-01'))->journalNo)->toBe('JV-2027-000001');
});

it('posts an opening journal with kind opening', function (): void {
    posterBooks();
    $student = (string) Str::uuid7();

    $ref = Postings::post(Postings::request([
        Postings::line('fees.receivable', Side::Debit, 250_000, $student),
        Postings::line('ledger.opening_equity', Side::Credit, 250_000),
    ], '2027-01-01', kind: PostingKind::Opening));

    expect(Journal::query()->findOrFail($ref->id)->kind)->toBe(JournalKind::Opening);
});

it('refuses a line on accumulated surplus unless the journal is an opening one', function (): void {
    posterBooks();
    $surplus = fn (PostingKind $kind): PostingRequest => Postings::request([
        Postings::line('3900', Side::Debit, 500_000),
        Postings::line('3100', Side::Credit, 500_000),
    ], '2027-01-01', kind: $kind);

    expect(refusedWith(fn () => Postings::post($surplus(PostingKind::Normal))))->toBe('form|ledger.surplus_opening_only')
        ->and(journalNumbersTaken('2027'))->toBe(0);

    $opening = Postings::post($surplus(PostingKind::Opening));
    expect(Journal::query()->findOrFail($opening->id)->lines()->count())->toBe(2);
});

it('leaves a line on an account the database refuses to the database', function (): void {
    posterBooks();
    app(ArchiveAccount::class)->handle(LedgerChart::account('1300'));

    // The Poster resolves ids as given; the lines trigger is the check.
    $thrown = null;
    try {
        Postings::post(Postings::request([Postings::line('1010', Side::Debit, 100), new PostingLine(AccountRef::id(LedgerChart::account('1300')->id), Side::Credit, Money::chhetrum(100))]));
    } catch (QueryException $e) {
        $thrown = $e;
    }

    expect($thrown === null ? null : Violation::constraint($thrown))->toBe('journal_lines_account_archived');
});
