<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApproveJournalDraft;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\CopyJournalDraft;
use App\Modules\Ledger\Actions\DiscardJournalDraft;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\RejectJournalDraft;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveAccount;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Livewire\Approvals\Journals as JournalApprovals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Posting\LedgerPoster;
use App\Modules\Ledger\Support\AccountInUse;
use App\Modules\Ledger\Support\JournalApprovalsShown;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\Role;
use App\Platform\Database\NotInTransaction;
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
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\ManualJournals;
use Tests\Support\Postings;

/*
 * Manual journals (design 3.11, 4.4 P18, 6.3; D42; plan L3, M8, M10): a draft the accountant saves while it is work in
 * progress, posted once it balances as kind manual with the draft as its source, reversed with a reason. A line on
 * receivable, advance or payable goes to the principal with a reason, whose approval is the override (Review Focus 6,
 * ruling R1); every draft does while the school switches approval on; never decided by its author or submitter.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-02-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with its 2027 books (switched over on 1 January), its principal, and its accountant signed in.
 *
 * @return array{School, User, User}
 */
function manualBooks(): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return [$school, $accountant, $principal];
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
    $draft = ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 100_000)]);
    expect($draft->status)->toBe(JournalDraftStatus::Draft)
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.unbalanced');

    $draft = ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 100_000), ManualJournals::line('1100', Side::Credit, 90_000)], draft: $draft);
    expect($draft->lines()->count())->toBe(2)
        ->and($draft->total_amount->chhetrum)->toBe(100_000)
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.unbalanced')
        ->and(Journal::query()->count())->toBe(0)
        ->and($draft->refresh()->status)->toBe(JournalDraftStatus::Draft);

    // A draft keeps at least one line, of something.
    expect(refusedWith(fn () => ManualJournals::draft([], draft: $draft)))->toBe('lines|ledger.manual.no_lines')
        ->and(refusedWith(fn () => ManualJournals::draft([['account_id' => (string) Str::uuid7(), 'side' => Side::Debit, 'amount' => Money::chhetrum(1), 'party' => null, 'memo' => null]], draft: $draft)))->toBe('lines|ledger.manual.account_invalid')
        ->and(refusedWith(fn () => ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 1)], draft: $draft, description: ' ')))->toBe('description|ledger.manual.description_required')
        ->and($draft->lines()->count())->toBe(2);

    // Balanced, it posts; a group is refused before the database would.
    $draft = ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 100_000), ManualJournals::line('1500', Side::Credit, 100_000)], draft: $draft);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.account_not_postable');
    $draft = ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 60_000), ManualJournals::line('5110', Side::Debit, 40_000), ManualJournals::line('1100', Side::Credit, 100_000)], draft: $draft);
    expect(app(PostManualJournal::class)->handle($draft)->journalNo)->toBe('JV-2027-000001');
});

it('a manual journal on a control account needs the override and a reason', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    $receivable = fn (?PartyRef $party = null): array => [ManualJournals::line('1200', Side::Debit, 50_000, $party ?? $pema), ManualJournals::line('4290', Side::Credit, 50_000)];

    // The accountant alone cannot post it: it always goes for approval, though the school has approval switched off.
    $draft = ManualJournals::draft($receivable(), override: 'The old books carried it');
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.not_approved');

    // To submit it the accountant gives a reason and the party (of the account's kind); not the override.
    $draft = ManualJournals::draft($receivable(), override: ' ', draft: $draft);
    expect($draft->override_reason)->toBeNull()
        ->and(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBe('form|ledger.manual.control_reason');
    $draft = ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000), ManualJournals::line('4290', Side::Credit, 50_000)], override: 'The old books carried it', draft: $draft);
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBe('form|ledger.manual.party_required');
    $draft = ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)], override: 'The old books carried it', draft: $draft);
    // With no control line it needs no approval; a party on an ordinary line is refused when it posts.
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.party_not_allowed');

    // A party the school does not know is refused at once (review I2): a random id, another school's student.
    $theirs = inSchool(School::factory()->create(), fn (): string => Student::factory()->create()->id);
    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => ManualJournals::draft($receivable(new PartyRef(PartyKind::Student, (string) Str::uuid7())), override: 'x', draft: $draft)))->toBe('lines|ledger.manual.party_unknown')
        ->and(refusedWith(fn () => ManualJournals::draft($receivable(new PartyRef(PartyKind::Student, $theirs)), override: 'x', draft: $draft)))->toBe('lines|ledger.manual.party_unknown');

    $draft = ManualJournals::draft($receivable(), override: 'The old books carried it', draft: $draft);
    app(SubmitJournalDraft::class)->handle($draft);

    // Its maker never approves it, even holding the override too (author or submitter).
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $own = ManualJournals::draft($receivable(), override: 'Mine');
    app(SubmitJournalDraft::class)->handle($own);
    expect(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($own)))->toBe('decision|'.ApprovalRefused::MAKER);

    // The principal approves (the override), then the accountant posts; the override is audited with its approver.
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $accountant);
    $ref = app(PostManualJournal::class)->handle($draft);
    $overridden = dbRow("select reason, after from audit_events where action = 'ledger.control.overridden'");
    expect(manualAudit($draft->id))->toContain('ledger.journal.posted', 'ledger.control.overridden')
        ->and($overridden['reason'])->toBe('The old books carried it')
        ->and(is_string($overridden['after']) ? json_decode($overridden['after'], true) : $overridden['after'])->toMatchArray(['approved_by_user_id' => $principal->id]);

    // Advance and payable are control accounts too.
    $other = ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 1_000), ManualJournals::line('2100', Side::Credit, 1_000, $pema)], override: 'A correction');
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($other)))->toBe('form|ledger.manual.not_approved');

    // Its reversal needs the override alone: not the accountant's; the principal's, who holds no ledger.journal.post.
    expect(refusedWith(fn () => app(ReverseJournal::class)->handle($ref->id, 'Posted to the wrong student')))->toBe('journal|ledger.reverse.control_override');
    ActsInSchool::signedIn($school, $principal);
    expect(app(ReverseJournal::class)->handle($ref->id, 'Posted to the wrong student')->entryDate->toDateString())->toBe('2027-01-20')
        ->and(dbStrings("select reason from audit_events where action = 'ledger.control.overridden' order by occurred_at, id"))->toBe(['The old books carried it', 'Posted to the wrong student']);

    // A journal on ordinary accounts is not the principal's to reverse.
    ActsInSchool::signedIn($school, $accountant);
    $plain = app(PostManualJournal::class)->handle(ManualJournals::stationery());
    ActsInSchool::signedIn($school, $principal);
    expect(fn () => app(ReverseJournal::class)->handle($plain->id, 'No'))->toThrow(AuthorizationException::class);
});

it('never lets anyone who ever edited a draft approve it (re-review I1, I1b)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);

    // The accountant writes a draft; a colleague holding both permissions writes control lines into it; the
    // accountant saves it again (no change) and submits it, so the colleague is no longer its last editor. The
    // colleague is still among its editors, so a maker: not theirs to approve, nor listed for them.
    ActsInSchool::signedIn($school, $accountant);
    $draft = ManualJournals::stationery();
    ActsInSchool::signedIn($school, $both);
    $lines = [ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)];
    $draft = ManualJournals::draft($lines, override: 'A correction', draft: $draft);
    ActsInSchool::signedIn($school, $accountant);
    $draft = ManualJournals::draft($lines, override: 'A correction', draft: $draft);
    app(SubmitJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $both);
    expect([$draft->created_by_user_id, $draft->updated_by_user_id, $draft->editor_user_ids, $draft->submitted_by_user_id])->toBe([$accountant->id, $accountant->id, [$accountant->id, $both->id], $accountant->id])
        ->and(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($draft)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectJournalDraft::class)->handle($draft, 'No')))->toBe('decision|'.ApprovalRefused::MAKER);
    Livewire::test(JournalApprovals::class)->assertDontSee('Depreciation for January');

    // As sms_app: once submitted, its editors are fixed; and no editor is ever dropped.
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $draft->id)->update(['editor_user_ids' => json_encode([$accountant->id])]), 'journal_drafts_editors');
    $open = ManualJournals::stationery();
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $open->id)->update(['editor_user_ids' => '[]']), 'journal_drafts_editors');

    // The principal, who wrote none of it, may.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(JournalApprovals::class)->assertSee('Depreciation for January');
    expect(app(ApproveJournalDraft::class)->handle($draft)->status)->toBe(JournalDraftStatus::Approved);
});

it('counts the last editor of a draft written before its editors were kept (fix round 4)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $lines = [ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)];

    // A draft as the editors migration left it (its backfill reached no row): the accountant's, a colleague holding
    // both permissions its last editor, its editors empty.
    $old = function (string $description) use ($accountant, $both, $pema): JournalDraft {
        $draft = JournalDraft::factory()->create(['description' => $description, 'override_reason' => 'A correction', 'created_by_user_id' => $accountant->id, 'updated_by_user_id' => $both->id]);
        foreach ([['1200', 50_000, 0, $pema], ['4290', 0, 50_000, null]] as $at => [$code, $debit, $credit, $party]) {
            JournalDraftLine::query()->create([
                'journal_draft_id' => $draft->id, 'line_no' => $at + 1, 'account_id' => ManualJournals::line($code, Side::Debit, 1)['account_id'],
                'debit_amount' => Money::chhetrum($debit), 'credit_amount' => Money::chhetrum($credit), 'party_kind' => $party?->kind, 'party_id' => $party?->id,
            ]);
        }

        return $draft->refresh();
    };

    // Submitted as it is: the last editor is a maker, so it is not theirs to decide, nor listed for them.
    $draft = $old('An old correction');
    app(SubmitJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $both);
    expect($draft->editor_user_ids)->toBe([])
        ->and(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($draft)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectJournalDraft::class)->handle($draft, 'No')))->toBe('decision|'.ApprovalRefused::MAKER);
    Livewire::test(JournalApprovals::class)->assertDontSee('An old correction');

    // Saved again by the accountant first: the colleague is no longer its last editor, and is kept among its editors.
    ActsInSchool::signedIn($school, $accountant);
    $saved = ManualJournals::draft($lines, override: 'A correction', draft: $old('Another old correction'), description: 'Another old correction');
    app(SubmitJournalDraft::class)->handle($saved);
    ActsInSchool::signedIn($school, $both);
    expect([$saved->updated_by_user_id, $saved->editor_user_ids])->toBe([$accountant->id, [$accountant->id, $both->id]])
        ->and(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($saved)))->toBe('decision|'.ApprovalRefused::MAKER);
    Livewire::test(JournalApprovals::class)->assertDontSee('Another old correction');

    // The principal, who wrote none of either, sees both and may decide them.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(JournalApprovals::class)->assertSee('An old correction')->assertSee('Another old correction');
    expect(app(ApproveJournalDraft::class)->handle($draft)->status)->toBe(JournalDraftStatus::Approved);
});

it('keeps the makers of a rejected draft on its copy (fix round 4)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);

    // The accountant writes a draft, a colleague holding both permissions writes its control lines, the accountant
    // submits it and the principal rejects it.
    ActsInSchool::signedIn($school, $accountant);
    $draft = ManualJournals::stationery();
    ActsInSchool::signedIn($school, $both);
    $draft = ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)], override: 'A correction', draft: $draft);
    ActsInSchool::signedIn($school, $accountant);
    app(SubmitJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $principal);
    app(RejectJournalDraft::class)->handle($draft, 'Explain it');

    // The accountant copies it unchanged and submits the copy: the colleague's lines are still the colleague's.
    ActsInSchool::signedIn($school, $accountant);
    $copy = app(CopyJournalDraft::class)->handle($draft);
    app(SubmitJournalDraft::class)->handle($copy);
    ActsInSchool::signedIn($school, $both);
    expect([$copy->created_by_user_id, $copy->editor_user_ids])->toBe([$accountant->id, [$accountant->id, $both->id]])
        ->and(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($copy)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectJournalDraft::class)->handle($copy, 'No')))->toBe('decision|'.ApprovalRefused::MAKER);
    Livewire::test(JournalApprovals::class)->assertDontSee('Depreciation for January');

    // The principal approves the copy. An approved draft, and a posted one, is never copied: no copy starts without
    // the makers of its lines.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(JournalApprovals::class)->assertSee('Depreciation for January');
    app(ApproveJournalDraft::class)->handle($copy);
    ActsInSchool::signedIn($school, $both);
    expect(refusedWith(fn () => app(CopyJournalDraft::class)->handle($copy)))->toBe('form|ledger.manual.copy_rejected_only');
    app(PostManualJournal::class)->handle($copy);
    expect($copy->status)->toBe(JournalDraftStatus::Posted)
        ->and(refusedWith(fn () => app(CopyJournalDraft::class)->handle($copy)))->toBe('form|ledger.manual.copy_rejected_only');
});

it('takes a staff member on salaries payable, and refuses a party no module of the school names (re-review m1)', function (): void {
    [$school, , $principal] = manualBooks();
    $karma = Staff::factory()->create(['name' => 'Karma Wangdi', 'staff_no' => 'ST-07']);

    // Salaries payable carries a staff member, whom People names.
    $draft = ManualJournals::draft([ManualJournals::line('5010', Side::Debit, 20_000), ManualJournals::line('2300', Side::Credit, 20_000, new PartyRef(PartyKind::Staff, $karma->id))], override: 'December salary owed');
    app(SubmitJournalDraft::class)->handle($draft);
    expect($draft->status)->toBe(JournalDraftStatus::Submitted)
        ->and(refusedWith(fn () => ManualJournals::draft([ManualJournals::line('5010', Side::Debit, 1), ManualJournals::line('2300', Side::Credit, 1, new PartyRef(PartyKind::Staff, (string) Str::uuid7()))], override: 'x')))->toBe('lines|ledger.manual.party_unknown')
        // A supplier no module names (Payables is off here, so none is): the same refusal; Payables' own tests show
        // a supplier it holds is taken (tests/Modules/Payables/SuppliersTest.php).
        ->and(refusedWith(fn () => ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 1), ManualJournals::line('2000', Side::Credit, 1, new PartyRef(PartyKind::Supplier, (string) Str::uuid7()))], override: 'x')))->toBe('lines|ledger.manual.party_unknown');
});

it('reversing twice is refused', function (): void {
    manualBooks();
    $draft = ManualJournals::stationery();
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
    $late = app(PostManualJournal::class)->handle(ManualJournals::stationery('2027-01-25'));
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole());
    expect(app(ReverseJournal::class)->handle($late->id, 'Entered twice')->entryDate->toDateString())->toBe('2027-02-10');
});

it('posts as kind manual with the draft as its source', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $draft = ManualJournals::stationery();

    $ref = app(PostManualJournal::class)->handle($draft);
    $journal = Journal::query()->with('lines.account')->findOrFail($ref->id);
    expect([$journal->kind, $journal->source_type, $journal->source_id, $journal->source_event, $journal->description, $journal->entry_date->toDateString(), $journal->total_amount->chhetrum])
        ->toBe([JournalKind::Manual, 'ledger.manual', $draft->id, 'posted', 'Depreciation for January', '2027-01-20', 100_000])
        // The lines as entered, the money account among them (design 3.11).
        ->and($journal->lines->map(fn (JournalLine $line): array => [$line->account()->firstOrFail()->code, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->memo])->all())
        ->toBe([['5120', 100_000, 0, 'Printer paper'], ['1100', 0, 100_000, null]]);

    expect([$draft->status, $draft->posted_by_user_id, $draft->posted_at?->toDateString(), $draft->created_by_user_id])->toBe([JournalDraftStatus::Posted, $accountant->id, '2027-02-10', $accountant->id])
        ->and(manualAudit($draft->id))->toContain('ledger.journal.posted')
        // A second click finds it posted.
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.not_a_draft')
        ->and(Journal::query()->count())->toBe(1);

    // Accumulated surplus is the opening journal's only.
    $surplus = ManualJournals::draft([ManualJournals::line('3100', Side::Debit, 1_000), ManualJournals::line('1100', Side::Credit, 1_000)]);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($surplus)))->toBe('form|ledger.surplus_opening_only');

    // Only the accountant posts (ledger.journal.post).
    ActsInSchool::signedIn($school, $principal);
    expect(fn () => app(PostManualJournal::class)->handle($surplus))->toThrow(AuthorizationException::class);
});

it('a posted draft cannot be changed', function (): void {
    manualBooks();
    $draft = ManualJournals::stationery();
    app(PostManualJournal::class)->handle($draft);
    $line = $draft->lines()->firstOrFail();

    // As sms_app: the draft is frozen whole, and its lines with it.
    expect(DB::connection()->getConfig('username'))->toBe('sms_app');
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $draft->id)->update(['override_reason' => 'Later']), 'journal_drafts_freeze');
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $draft->id)->update(['status' => 'draft']), 'journal_drafts_posted_complete');
    expectViolation(fn () => DB::table('journal_draft_lines')->where('id', $line->id)->update(['memo' => 'Changed']), 'journal_draft_lines_draft');
    expectViolation(fn () => DB::table('journal_draft_lines')->where('id', $line->id)->delete(), 'journal_draft_lines_draft');
    expectViolation(fn () => JournalDraftLine::factory()->create(['journal_draft_id' => $draft->id, 'line_no' => 9]), 'journal_draft_lines_draft');
    expect(fn () => DB::transaction(fn () => DB::table('journal_drafts')->where('id', $draft->id)->delete()))->toThrow(QueryException::class, 'permission denied');

    // A line has one side, and a party with its kind.
    $open = ManualJournals::stationery();
    expectViolation(fn () => JournalDraftLine::factory()->create(['journal_draft_id' => $open->id, 'line_no' => 9, 'debit_amount' => Money::chhetrum(5), 'credit_amount' => Money::chhetrum(5)]), 'journal_draft_lines_one_side');
    expectViolation(fn () => JournalDraftLine::factory()->create(['journal_draft_id' => $open->id, 'line_no' => 9, 'party_id' => (string) Str::uuid7()]), 'journal_draft_lines_party_pair');

    // And the Action says so in words.
    expect(refusedWith(fn () => ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 1)], draft: $draft)))->toBe('form|ledger.manual.not_a_draft');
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
    [$school, $accountant, $principal] = manualBooks();

    // Off by default (D42): a draft on ordinary accounts has nothing to submit.
    $draft = ManualJournals::stationery();
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBe('form|ledger.manual.approval_off');

    // The principal switches it on (settings.money.manage); the accountant may not.
    expect(fn () => app(SaveSetting::class)->handle(JournalDraft::NEEDS_APPROVAL_SETTING, true))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($school, $principal);
    app(SaveSetting::class)->handle(JournalDraft::NEEDS_APPROVAL_SETTING, true);
    ActsInSchool::signedIn($school, $accountant);

    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.not_approved');
    $unbalanced = ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 100_000)]);
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($unbalanced)))->toBe('form|ledger.manual.unbalanced');

    app(SubmitJournalDraft::class)->handle($draft);
    expect($draft->status)->toBe(JournalDraftStatus::Submitted)
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.not_approved')
        ->and(refusedWith(fn () => ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 1)], draft: $draft)))->toBe('form|ledger.manual.not_a_draft')
        // The accountant holds no override.
        ->and(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($draft)))->toBe('decision|'.ApprovalRefused::PERMISSION);

    // The maker never decides, even holding both roles: as its submitter, and as its author when another submits it.
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $own = ManualJournals::stationery();
    app(SubmitJournalDraft::class)->handle($own);
    $authored = ManualJournals::stationery();
    expect(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($own)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectJournalDraft::class)->handle($own, 'No')))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and($own->refresh()->status)->toBe(JournalDraftStatus::Submitted);
    ActsInSchool::signedIn($school, $accountant);
    app(SubmitJournalDraft::class)->handle($authored);
    ActsInSchool::signedIn($school, $both);
    expect(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($authored)))->toBe('decision|'.ApprovalRefused::MAKER);

    // The principal approves the accountant's, once; the accountant then posts it.
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($draft);
    expect($draft->status)->toBe(JournalDraftStatus::Approved)
        ->and(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($draft)))->toBe('decision|ledger.manual.not_submitted')
        ->and(manualAudit($draft->id))->toContain('ledger.journal_draft.submitted', 'ledger.journal_draft.approved');
    ActsInSchool::signedIn($school, $accountant);
    app(PostManualJournal::class)->handle($draft);
    expect($draft->status)->toBe(JournalDraftStatus::Posted);

    // A rejection takes a reason and is final; it is corrected by a copy, a new draft.
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(RejectJournalDraft::class)->handle($own, ' ')))->toBe('reason|ledger.manual.decision_reason_required');
    app(RejectJournalDraft::class)->handle($own, 'Wrong account');
    expect($own->status)->toBe(JournalDraftStatus::Rejected)
        ->and($own->decision_reason)->toBe('Wrong account');
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $own->id)->update(['description' => 'Fixed']), 'journal_drafts_freeze');

    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($own)))->toBe('form|ledger.manual.not_approved');
    $copy = app(CopyJournalDraft::class)->handle($own);
    $lines = fn (JournalDraft $of): array => $of->lines()->get()->map(fn (JournalDraftLine $line): array => [$line->account_id, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->memo])->all();
    expect($copy->id)->not->toBe($own->id)
        ->and([$copy->status, $copy->description, $copy->entry_date->toDateString(), $copy->created_by_user_id])->toBe([JournalDraftStatus::Draft, $own->description, '2027-01-20', $accountant->id])
        ->and($lines($copy))->toBe($lines($own))
        // Only a rejected draft is copied.
        ->and(refusedWith(fn () => app(CopyJournalDraft::class)->handle($copy)))->toBe('form|ledger.manual.copy_rejected_only');
});

it('a manual journal dated in a closed month is refused', function (): void {
    manualBooks();
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole());
    $draft = ManualJournals::stationery('2027-01-20');

    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('entry_date|ledger.period_closed')
        ->and($draft->refresh()->status)->toBe(JournalDraftStatus::Draft)
        ->and(Journal::query()->count())->toBe(0);

    // Dated in February, it posts.
    $draft = ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 100_000), ManualJournals::line('1100', Side::Credit, 100_000)], '2027-02-03', draft: $draft);
    expect(app(PostManualJournal::class)->handle($draft)->entryDate->toDateString())->toBe('2027-02-03');
});

it('lets only PostManualJournal call LedgerPoster::postManual (review m9)', function (): void {
    $callers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), '->postManual(')) {
            $callers[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($callers)->toBe(['app/Modules/Ledger/Actions/PostManualJournal.php']);
});

it('hands the Poster the override only for an approved draft, so its control guard stands behind mayPost (phase L review I5)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    $draft = ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)], override: 'The old books carried it');
    app(SubmitJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $accountant);

    // The Poster itself refuses control lines without the override.
    $request = new PostingRequest(CarbonImmutable::parse('2027-01-20'), 'Unapproved', PostManualJournal::SOURCE_TYPE, (string) Str::uuid7(), PostManualJournal::EVENT, [
        new PostingLine(AccountRef::id(LedgerChart::account('1200')->id), Side::Debit, Money::chhetrum(100), $pema),
        new PostingLine(AccountRef::id(LedgerChart::account('4290')->id), Side::Credit, Money::chhetrum(100)),
    ]);
    expect(refusedWith(fn () => DB::transaction(fn () => app(LedgerPoster::class)->postManual($request, false))))->toBe('form|ledger.manual.control_account');

    // Were mayPost() ever to let through a draft no one decided (simulated here: its approver read back as none), the
    // Action no longer hands the Poster the override, so the Poster refuses it.
    JournalDraft::retrieved(function (JournalDraft $read): void {
        $read->setRawAttributes([...$read->getAttributes(), 'decided_by_user_id' => null], true);
    });
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($draft)))->toBe('form|ledger.manual.control_account')
        ->and(Journal::query()->count())->toBe(0);
});

it('posts a manual journal only inside the caller\'s transaction, told before its control check', function (): void {
    manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    // A control line without the override: the Poster would refuse it, but the transaction is told about first.
    $request = new PostingRequest(CarbonImmutable::parse('2027-01-20'), 'Outside', PostManualJournal::SOURCE_TYPE, (string) Str::uuid7(), PostManualJournal::EVENT, [
        new PostingLine(AccountRef::id(LedgerChart::account('1200')->id), Side::Debit, Money::chhetrum(100), $pema),
        new PostingLine(AccountRef::id(LedgerChart::account('4290')->id), Side::Credit, Money::chhetrum(100)),
    ]);

    expect(fn () => app(LedgerPoster::class)->postManual($request, false))->toThrow(NotInTransaction::class, 'LedgerPoster::postManual() runs only inside the transaction')
        ->and(Journal::query()->count())->toBe(0);
});

it('refuses at submit what the Poster would refuse at post, so an approved draft can post (phase L review I2a)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    $control = fn (string $date, ?JournalDraft $draft = null): JournalDraft => ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)], $date, override: 'A correction', draft: $draft);

    // Dated before the switch-over (2026 for 2027).
    $draft = $control('2026-12-20');
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBe('entry_date|ledger.before_switch_over');

    // Dated in a closed month.
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole());
    $draft = $control('2027-01-20', $draft);
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBe('entry_date|ledger.period_closed');

    // With a line on accumulated surplus, which only the opening journal carries.
    $draft = ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('3100', Side::Credit, 50_000)], '2027-02-03', override: 'A correction', draft: $draft);
    expect(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($draft)))->toBe('form|ledger.surplus_opening_only')
        ->and($draft->refresh()->status)->toBe(JournalDraftStatus::Draft);

    // In an open month, it goes.
    $draft = $control('2027-02-03', $draft);
    expect(app(SubmitJournalDraft::class)->handle($draft)->status)->toBe(JournalDraftStatus::Submitted);
});

it('refuses a manual journal dated after today, at submit and at post (phase L ruling m1)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);

    // Today is 10 February: the 11th is refused, at post and at submit; the 10th posts.
    $plain = ManualJournals::stationery('2027-02-11');
    $control = ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)], '2027-02-11', override: 'A correction');
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($plain)))->toBe('entry_date|ledger.manual.date_future')
        ->and(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($control)))->toBe('entry_date|ledger.manual.date_future')
        ->and(Journal::query()->count())->toBe(0);

    $plain = ManualJournals::stationery('2027-02-10');
    expect(app(PostManualJournal::class)->handle($plain)->entryDate->toDateString())->toBe('2027-02-10');
});

it('discards a draft, a waiting one or an approved one with a reason, and a discarded draft is final (phase L review I2b)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    $control = fn (): JournalDraft => ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)], override: 'A correction');

    // A plain draft nobody wants: a reason is needed, then it is discarded, audited with the reason, and frozen.
    $plain = ManualJournals::stationery();
    expect(refusedWith(fn () => app(DiscardJournalDraft::class)->handle($plain, ' ')))->toBe('reason|ledger.manual.discard_reason_required');
    app(DiscardJournalDraft::class)->handle($plain, 'Entered twice');
    expect($plain->status)->toBe(JournalDraftStatus::Discarded)
        ->and($plain->refresh()->status)->toBe(JournalDraftStatus::Discarded)
        ->and(dbRow("select reason from audit_events where action = 'ledger.journal_draft.discarded' and subject_id = ?", [$plain->id])['reason'])->toBe('Entered twice');
    expectViolation(fn () => DB::table('journal_drafts')->where('id', $plain->id)->update(['status' => 'draft']), 'journal_drafts_freeze');

    // Nothing more is done with it.
    expect(refusedWith(fn () => ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 100), ManualJournals::line('1100', Side::Credit, 100)], draft: $plain)))->toBe('form|ledger.manual.not_a_draft')
        ->and(refusedWith(fn () => app(SubmitJournalDraft::class)->handle($plain)))->toBe('form|ledger.manual.not_a_draft')
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($plain)))->toBe('form|ledger.manual.not_a_draft')
        ->and(refusedWith(fn () => app(DiscardJournalDraft::class)->handle($plain, 'Again')))->toBe('form|ledger.manual.not_discardable');

    // Its maker takes back one waiting for a decision: it leaves the principal's list.
    $waiting = $control();
    app(SubmitJournalDraft::class)->handle($waiting);
    app(DiscardJournalDraft::class)->handle($waiting, 'Sent too soon');
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(ApproveJournalDraft::class)->handle($waiting)))->toBe('decision|ledger.manual.not_submitted')
        ->and(app(JournalApprovalsShown::class)->shows())->toBeFalse();

    // An approved one the accountant decides not to post.
    ActsInSchool::signedIn($school, $accountant);
    $approved = $control();
    app(SubmitJournalDraft::class)->handle($approved);
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($approved);
    expect(fn () => app(DiscardJournalDraft::class)->handle($approved, 'Not mine'))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($school, $accountant);
    app(DiscardJournalDraft::class)->handle($approved, 'Not needed after all');
    expect($approved->refresh()->status)->toBe(JournalDraftStatus::Discarded)
        ->and($approved->decision)->toBe(ApprovalDecision::Approved)
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($approved)))->toBe('form|ledger.manual.not_a_draft')
        ->and(Journal::query()->count())->toBe(0);

    // A rejected or posted draft is final already.
    $rejected = $control();
    app(SubmitJournalDraft::class)->handle($rejected);
    ActsInSchool::signedIn($school, $principal);
    app(RejectJournalDraft::class)->handle($rejected, 'No');
    ActsInSchool::signedIn($school, $accountant);
    $posted = ManualJournals::stationery();
    app(PostManualJournal::class)->handle($posted);
    expect(refusedWith(fn () => app(DiscardJournalDraft::class)->handle($rejected, 'x')))->toBe('form|ledger.manual.not_discardable')
        ->and(refusedWith(fn () => app(DiscardJournalDraft::class)->handle($posted, 'x')))->toBe('form|ledger.manual.not_discardable');
});

it('keeps an account on a waiting or approved draft from being archived or retyped (phase L review I2c)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $stationery = LedgerChart::account('5120');
    $repairs = app(SaveAccount::class)->handle(null, '5199', 'Repairs', AccountType::Expense, $stationery->parent_id, true, null);
    $draft = ManualJournals::draft([ManualJournals::line('5199', Side::Debit, 50_000), ManualJournals::line('1100', Side::Credit, 50_000)]);

    // A plain draft holds nothing: its account may still change (the draft is then refused when it posts).
    expect(app(AccountInUse::class)->check($repairs->id))->toBeFalse();

    // Once it waits for the principal, and once approved, the account stays as the principal saw it.
    ActsInSchool::signedIn($school, $principal);
    app(SaveSetting::class)->handle(JournalDraft::NEEDS_APPROVAL_SETTING, true);
    ActsInSchool::signedIn($school, $accountant);
    app(SubmitJournalDraft::class)->handle($draft);
    expect(refusedWith(fn () => app(ArchiveAccount::class)->handle($repairs)))->toBe('account|ledger.account.in_use')
        ->and(refusedWith(fn () => app(SaveAccount::class)->handle($repairs, '5199', 'Repairs', AccountType::Asset, $stationery->parent_id, true, null)))->toBe('type|ledger.account.kind_fixed');
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => app(ArchiveAccount::class)->handle($repairs)))->toBe('account|ledger.account.in_use');

    // Discarded, it holds nothing again.
    app(DiscardJournalDraft::class)->handle($draft, 'Not needed');
    app(ArchiveAccount::class)->handle($repairs);
    expect($repairs->refresh()->archived_at)->not->toBeNull();
});

it('lists as awaiting a user\'s decision only the waiting drafts they never made (phase L review m4)', function (): void {
    [$school, $accountant, $principal] = manualBooks();
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $pema = new PartyRef(PartyKind::Student, Student::factory()->create()->id);
    $control = fn (string $description): JournalDraft => ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)], override: 'A correction', description: $description);

    $waiting = $control('Waiting');
    app(SubmitJournalDraft::class)->handle($waiting);
    $edited = $control('Edited by the colleague');
    ActsInSchool::signedIn($school, $both);
    $edited = ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, $pema), ManualJournals::line('4290', Side::Credit, 50_000)], override: 'A correction', draft: $edited, description: 'Edited by the colleague');
    ActsInSchool::signedIn($school, $accountant);
    app(SubmitJournalDraft::class)->handle($edited);
    $discarded = $control('Discarded');
    app(SubmitJournalDraft::class)->handle($discarded);
    app(DiscardJournalDraft::class)->handle($discarded, 'Not needed');
    $control('Still a draft');

    $awaiting = fn (User $user): array => JournalDraft::query()->awaitingDecisionBy($user->id)->orderBy('description')->pluck('description')->all();
    expect($awaiting($principal))->toBe(['Edited by the colleague', 'Waiting'])
        ->and($awaiting($both))->toBe(['Waiting'])
        ->and($awaiting($accountant))->toBe([]);
});

it('an override on a student\'s receivable fails the nightly check until it is reversed, by design (phase L review I4)', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeePayments::school();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    expect(app(LedgerVerifier::class)->run()->passed())->toBeTrue();

    $draft = ManualJournals::draft([
        ManualJournals::line('1200', Side::Debit, 50_000, new PartyRef(PartyKind::Student, $pema->student_id)),
        ManualJournals::line('4290', Side::Credit, 50_000),
    ], '2026-11-10', override: 'The old books carried it');
    app(SubmitJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $accountant);
    $ref = app(PostManualJournal::class)->handle($draft);

    // The books now say Pema owes Nu. 500 more than her fee account: the check reports it.
    expect(app(LedgerVerifier::class)->run()->passed())->toBeFalse();

    // Reversed, the books and her fee account agree again.
    ActsInSchool::signedIn($school, $principal);
    app(ReverseJournal::class)->handle($ref->id, 'Matched by no fee entry');
    expect(app(LedgerVerifier::class)->run()->passed())->toBeTrue();
});
