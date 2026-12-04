<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApproveJournalDraft;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\RejectJournalDraft;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveJournalDraft;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Models\JournalLine;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * Manual journals (design 3.11, 4.4 P18, 6.3; D42; plan L3, M8, M10): a draft the accountant saves while it is work in
 * progress, posted once it balances as kind manual with the draft as its source, reversed with a reason; never on
 * receivable, advance or payable without the principal's override and a reason (Review Focus 6); approved by the
 * principal first when the school switches that on, and never by its maker.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-02-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with its 2027 books (switched over on 1 January) and its accountant signed in.
 *
 * @return array{School, User}
 */
function manualBooks(): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return [$school, $accountant];
}

/**
 * One line of a draft, on the account with $code.
 *
 * @return array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}
 */
function manualLine(string $code, Side $side, int $chhetrum, ?PartyRef $party = null, ?string $memo = null): array
{
    return ['account_id' => LedgerChart::account($code)->id, 'side' => $side, 'amount' => Money::chhetrum($chhetrum), 'party' => $party, 'memo' => $memo];
}

/**
 * A draft saved by whoever is signed in.
 *
 * @param  list<array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}>  $lines
 */
function manualDraft(array $lines, string $date = '2027-01-20', ?string $override = null, ?JournalDraft $draft = null): JournalDraft
{
    return app(SaveJournalDraft::class)->handle($draft, CarbonImmutable::parse($date), 'Depreciation for January', $lines, $override);
}

/** A balanced draft: Nu. 1,000 of stationery paid from the bank. */
function stationeryDraft(string $date = '2027-01-20'): JournalDraft
{
    return manualDraft([manualLine('5120', Side::Debit, 100_000, memo: 'Printer paper'), manualLine('1100', Side::Credit, 100_000)], $date);
}

/**
 * The audit actions written about $subjectId, in order.
 *
 * @return list<string>
 */
function manualAudit(string $subjectId): array
{
    return dbStrings('select action from audit_events where subject_id = ? order by occurred_at, id', [$subjectId]);
}

it('a draft that does not balance cannot be posted', function (): void {
    manualBooks();

    // Work in progress is saved as it is: one line, then two that differ.
    $draft = manualDraft([manualLine('5120', Side::Debit, 100_000)]);
    expect($draft->status)->toBe(JournalDraftStatus::Draft)
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.unbalanced');

    $draft = manualDraft([manualLine('5120', Side::Debit, 100_000), manualLine('1100', Side::Credit, 90_000)], draft: $draft);
    expect($draft->lines()->count())->toBe(2)
        ->and($draft->total_amount->chhetrum)->toBe(100_000)
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.unbalanced')
        ->and(Journal::query()->count())->toBe(0)
        ->and($draft->refresh()->status)->toBe(JournalDraftStatus::Draft);

    // A draft keeps at least one line, of something.
    expect(refusedWith(fn () => manualDraft([], draft: $draft)))->toBe('lines|ledger.manual.no_lines')
        ->and(refusedWith(fn () => manualDraft([['account_id' => (string) Str::uuid7(), 'side' => Side::Debit, 'amount' => Money::chhetrum(1), 'party' => null, 'memo' => null]], draft: $draft)))->toBe('lines|ledger.manual.account_invalid')
        ->and(refusedWith(fn () => app(SaveJournalDraft::class)->handle($draft, CarbonImmutable::parse('2027-01-20'), ' ', [manualLine('5120', Side::Debit, 1)], null)))->toBe('description|ledger.manual.description_required')
        ->and($draft->lines()->count())->toBe(2);

    // Balanced, it posts; an archived account or a group is refused before the database would.
    $draft = manualDraft([manualLine('5120', Side::Debit, 100_000), manualLine('1500', Side::Credit, 100_000)], draft: $draft);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.account_not_postable');
    $draft = manualDraft([manualLine('5120', Side::Debit, 60_000), manualLine('5110', Side::Debit, 40_000), manualLine('1100', Side::Credit, 100_000)], draft: $draft);
    expect(app(PostManualJournal::class)->handle($draft)->journalNo)->toBe('JV-2027-000001');
});

it('a manual journal on a control account needs the override and a reason', function (): void {
    [$school] = manualBooks();
    $student = new PartyRef(PartyKind::Student, (string) Str::uuid7());

    // The accountant may not touch Fees receivable at all: no override.
    $draft = manualDraft([manualLine('1200', Side::Debit, 50_000, $student), manualLine('4290', Side::Credit, 50_000)], override: 'Old books carried it');
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.control_account');

    // Someone holding the override too still needs a reason, and the line its party (of the account's kind).
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $draft = manualDraft([manualLine('1200', Side::Debit, 50_000, $student), manualLine('4290', Side::Credit, 50_000)], override: ' ', draft: $draft);
    expect($draft->override_reason)->toBeNull()
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.control_account');
    $draft = manualDraft([manualLine('1200', Side::Debit, 50_000), manualLine('4290', Side::Credit, 50_000)], override: 'Old books carried it', draft: $draft);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.party_required');
    $draft = manualDraft([manualLine('1200', Side::Debit, 50_000, new PartyRef(PartyKind::Supplier, (string) Str::uuid7())), manualLine('4290', Side::Credit, 50_000)], override: 'Old books carried it', draft: $draft);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.party_required');
    $draft = manualDraft([manualLine('5120', Side::Debit, 50_000, $student), manualLine('4290', Side::Credit, 50_000)], override: 'Old books carried it', draft: $draft);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.party_not_allowed')
        ->and(Journal::query()->count())->toBe(0);

    // With both, it posts; the override is audited with its reason.
    $draft = manualDraft([manualLine('1200', Side::Debit, 50_000, $student), manualLine('4290', Side::Credit, 50_000)], override: 'Old books carried it', draft: $draft);
    $ref = app(PostManualJournal::class)->handle($draft);
    expect(manualAudit($draft->id))->toContain('ledger.journal.posted', 'ledger.control.overridden')
        ->and(dbRow("select reason from audit_events where action = 'ledger.control.overridden'")['reason'])->toBe('Old books carried it');

    // Advance and payable are control accounts too.
    foreach (['2100' => $student, '2000' => new PartyRef(PartyKind::Supplier, (string) Str::uuid7())] as $code => $party) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
        $other = manualDraft([manualLine('5120', Side::Debit, 1_000), manualLine((string) $code, Side::Credit, 1_000, $party)], override: 'A correction');
        expect(refusedWith(fn () => app(PostManualJournal::class)->handle($other)))->toBe('form|ledger.manual.control_account');
    }

    // Its reversal needs the override again.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    expect(refusedWith(fn () => app(ReverseJournal::class)->handle($ref->id, 'Posted to the wrong student')))->toBe('journal|ledger.reverse.control_override');
    ActsInSchool::signedIn($school, $both);
    expect(app(ReverseJournal::class)->handle($ref->id, 'Posted to the wrong student')->entryDate->toDateString())->toBe('2027-01-20');
});

it('reversing twice is refused', function (): void {
    manualBooks();
    $draft = stationeryDraft();
    $ref = app(PostManualJournal::class)->handle($draft);

    expect(refusedWith(fn () => app(ReverseJournal::class)->handle($ref->id, ' ')))->toBe('reason|ledger.reverse.reason_required');
    $reversal = app(ReverseJournal::class)->handle($ref->id, 'Entered twice');
    $journal = Journal::query()->findOrFail($reversal->id);
    expect([$journal->kind, $journal->source_type, $journal->source_id, $journal->source_event, $journal->reverses_journal_id])
        ->toBe([JournalKind::Reversal, 'ledger.manual', $draft->id, 'reversed', $ref->id])
        ->and($reversal->entryDate->toDateString())->toBe('2027-01-20')
        ->and(dbRow("select reason from audit_events where action = 'ledger.journal.reversed'")['reason'])->toBe('Entered twice');

    // Twice, and the reversal itself, are refused in words.
    expect(refusedWith(fn () => app(ReverseJournal::class)->handle($ref->id, 'Entered twice')))->toBe('journal|ledger.reverse.already_reversed')
        ->and(refusedWith(fn () => app(ReverseJournal::class)->handle($reversal->id, 'Undo the undo')))->toBe('journal|ledger.reverse.is_reversal')
        ->and(Journal::query()->count())->toBe(2);

    // A journal whose month is closed is reversed on today's date.
    $late = app(PostManualJournal::class)->handle(stationeryDraft('2027-01-25'));
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole());
    expect(app(ReverseJournal::class)->handle($late->id, 'Entered twice')->entryDate->toDateString())->toBe('2027-02-10');
});

it('posts as kind manual with the draft as its source', function (): void {
    [, $accountant] = manualBooks();
    $draft = stationeryDraft();

    $ref = app(PostManualJournal::class)->handle($draft);
    $journal = Journal::query()->with('lines.account')->findOrFail($ref->id);
    expect([$journal->kind, $journal->source_type, $journal->source_id, $journal->source_event, $journal->description, $journal->entry_date->toDateString(), $journal->total_amount->chhetrum])
        ->toBe([JournalKind::Manual, 'ledger.manual', $draft->id, 'posted', 'Depreciation for January', '2027-01-20', 100_000])
        // The lines as entered, the money account among them (design 3.11).
        ->and($journal->lines->map(fn (JournalLine $line): array => [$line->account()->firstOrFail()->code, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->memo])->all())
        ->toBe([['5120', 100_000, 0, 'Printer paper'], ['1100', 0, 100_000, null]]);

    $draft->refresh();
    expect([$draft->status, $draft->posted_by_user_id, $draft->posted_at?->toDateString()])->toBe([JournalDraftStatus::Posted, $accountant->id, '2027-02-10'])
        ->and(manualAudit($draft->id))->toContain('ledger.journal.posted')
        // A second click finds it posted.
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.not_a_draft')
        ->and(Journal::query()->count())->toBe(1);

    // Accumulated surplus is the opening journal's only.
    $surplus = manualDraft([manualLine('3100', Side::Debit, 1_000), manualLine('1100', Side::Credit, 1_000)]);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($surplus)))->toBe('form|ledger.surplus_opening_only');

    // Only the accountant posts (ledger.journal.post).
    ActsInSchool::signedIn(School::query()->findOrFail($draft->school_id), ActsInSchool::userWithRole(School::query()->findOrFail($draft->school_id), Role::Principal));
    expect(fn () => app(PostManualJournal::class)->handle(JournalDraft::query()->findOrFail($surplus->id)))->toThrow(AuthorizationException::class);
});

it('a posted draft cannot be changed', function (): void {
    manualBooks();
    $draft = stationeryDraft();
    app(PostManualJournal::class)->handle($draft);
    $line = $draft->lines()->firstOrFail();

    // As sms_app: the draft is frozen whole, and its lines with it.
    expect(DB::connection()->getConfig('username'))->toBe('sms_app');
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $draft->id)->update(['description' => 'Changed']), 'journal_drafts_freeze');
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $draft->id)->update(['override_reason' => 'Later']), 'journal_drafts_freeze');
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $draft->id)->update(['status' => 'draft']), 'journal_drafts_posted_complete');
    expectViolation(fn () => DB::table('journal_draft_lines')->where('id', $line->id)->update(['memo' => 'Changed']), 'journal_draft_lines_draft');
    expectViolation(fn () => DB::table('journal_draft_lines')->where('id', $line->id)->delete(), 'journal_draft_lines_draft');
    expectViolation(fn () => JournalDraftLine::factory()->create(['journal_draft_id' => $draft->id, 'line_no' => 9]), 'journal_draft_lines_draft');
    expect(fn () => DB::transaction(fn () => DB::table('journal_drafts')->where('id', $draft->id)->delete()))->toThrow(QueryException::class, 'permission denied');

    // A line has one side, and a party with its kind.
    $open = stationeryDraft();
    expectViolation(fn () => JournalDraftLine::factory()->create(['journal_draft_id' => $open->id, 'line_no' => 9, 'debit_amount' => Money::chhetrum(5), 'credit_amount' => Money::chhetrum(5)]), 'journal_draft_lines_one_side');
    expectViolation(fn () => JournalDraftLine::factory()->create(['journal_draft_id' => $open->id, 'line_no' => 9, 'party_id' => (string) Str::uuid7()]), 'journal_draft_lines_party_pair');

    // And the Action says so in words.
    expect(refusedWith(fn () => manualDraft([manualLine('5120', Side::Debit, 1)], draft: $draft)))->toBe('form|ledger.manual.not_a_draft');
});

it('a journal that came from a document is not reversed here', function (): void {
    manualBooks();
    $ref = Postings::post(Postings::request([Postings::line('5220', Side::Debit, 25_000), Postings::line('1100', Side::Credit, 25_000)], '2027-01-15'));

    expect(refusedWith(fn () => app(ReverseJournal::class)->handle($ref->id, 'Wrong')))->toBe('journal|ledger.reverse.by_document')
        ->and(__('ledger.reverse.by_document'))->toContain('void the document it came from')
        ->and(refusedWith(fn () => app(ReverseJournal::class)->handle((string) Str::uuid7(), 'Wrong')))->toBe('journal|ledger.reverse.not_found')
        ->and(Journal::query()->count())->toBe(1);
});

it('with approval switched on, the maker cannot approve and an unapproved draft does not post', function (): void {
    [$school, $accountant] = manualBooks();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    // Off by default (D42): nothing to submit.
    $draft = stationeryDraft();
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBe('form|ledger.manual.approval_off');

    // The principal switches it on (settings.money.manage); the accountant may not.
    expect(fn () => app(SaveSetting::class)->handle('ledger.manual_journal.needs_approval', true))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($school, $principal);
    app(SaveSetting::class)->handle('ledger.manual_journal.needs_approval', true);
    ActsInSchool::signedIn($school, $accountant);

    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.not_approved');
    $unbalanced = manualDraft([manualLine('5120', Side::Debit, 100_000)]);
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($unbalanced)))->toBe('form|ledger.manual.unbalanced');

    app(SubmitJournalDraft::class)->handle($draft);
    expect($draft->refresh()->status)->toBe(JournalDraftStatus::Submitted)
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.not_approved')
        ->and(refusedWith(fn () => manualDraft([manualLine('5120', Side::Debit, 1)], draft: $draft)))->toBe('form|ledger.manual.not_a_draft')
        // The accountant holds no override; the maker never decides, even holding both roles.
        ->and(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($draft)))->toBe('decision|'.ApprovalRefused::PERMISSION);

    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $own = stationeryDraft();
    app(SubmitJournalDraft::class)->handle($own);
    expect(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($own)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectJournalDraft::class)->handle($own, 'No')))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and($own->refresh()->status)->toBe(JournalDraftStatus::Submitted);

    // The principal approves the accountant's, once; the accountant then posts it.
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($draft);
    expect($draft->refresh()->status)->toBe(JournalDraftStatus::Approved)
        ->and(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($draft)))->toBe('decision|ledger.manual.not_submitted')
        ->and(manualAudit($draft->id))->toContain('ledger.journal_draft.submitted', 'ledger.journal_draft.approved');
    ActsInSchool::signedIn($school, $accountant);
    app(PostManualJournal::class)->handle($draft);
    expect($draft->refresh()->status)->toBe(JournalDraftStatus::Posted);

    // A rejection takes a reason and is final; it is corrected by a copy, a new draft.
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(RejectJournalDraft::class)->handle($own, ' ')))->toBe('reason|ledger.manual.decision_reason_required');
    app(RejectJournalDraft::class)->handle($own, 'Wrong account');
    expect($own->refresh()->status)->toBe(JournalDraftStatus::Rejected)
        ->and($own->decision_reason)->toBe('Wrong account');
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $own->id)->update(['description' => 'Fixed']), 'journal_drafts_freeze');

    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($own)))->toBe('form|ledger.manual.not_approved');
    $copy = app(SaveJournalDraft::class)->handle(null, $own->entry_date, $own->description, [], null, copyOf: $own);
    expect($copy->id)->not->toBe($own->id)
        ->and($copy->status)->toBe(JournalDraftStatus::Draft)
        ->and($copy->lines()->get()->map(fn (JournalDraftLine $line): array => [$line->account_id, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->memo])->all())
        ->toBe($own->lines()->get()->map(fn (JournalDraftLine $line): array => [$line->account_id, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->memo])->all())
        // Only a rejected draft is copied.
        ->and(refusedWith(fn () => app(SaveJournalDraft::class)->handle(null, $own->entry_date, 'x', [], null, copyOf: $copy)))->toBe('form|ledger.manual.copy_rejected_only');
});

it('a manual journal dated in a closed month is refused', function (): void {
    manualBooks();
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole());
    $draft = stationeryDraft('2027-01-20');

    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('entry_date|ledger.period_closed')
        ->and($draft->refresh()->status)->toBe(JournalDraftStatus::Draft)
        ->and(Journal::query()->count())->toBe(0);

    // Dated in February, it posts.
    $draft = manualDraft([manualLine('5120', Side::Debit, 100_000), manualLine('1100', Side::Credit, 100_000)], '2027-02-03', draft: $draft);
    expect(app(PostManualJournal::class)->handle($draft)->entryDate->toDateString())->toBe('2027-02-03');
});
