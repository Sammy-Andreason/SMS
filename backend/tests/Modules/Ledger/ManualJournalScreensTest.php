<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApproveJournalDraft;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Livewire\Approvals\Journals as JournalApprovals;
use App\Modules\Ledger\Livewire\JournalDrafts\Form as DraftForm;
use App\Modules\Ledger\Livewire\JournalDrafts\Index as DraftIndex;
use App\Modules\Ledger\Livewire\Journals\Show as JournalShow;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Actions\SaveSetting;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\ManualJournals;
use Tests\Support\Periods;
use Tests\Support\Postings;
use Tests\Support\ScreenPermissions;

/*
 * The manual journal screens (design 7.2, 3.11): the drafts by status, the line grid with its running totals (Post is
 * disabled until debits and credits agree), Reverse on a posted manual journal's page, and the principal's approvals
 * (when the school switches approval on). The accountant's (ledger.journal.post); the approvals the principal's
 * (ledger.control.override); never a facilitator's (Review Focus 10).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A saved draft of stationery paid from the bank, saved by whoever is signed in. */
function screenDraft(string $description = 'Stationery for the office'): JournalDraft
{
    return ManualJournals::stationery('2026-12-10', description: $description);
}

it('shows the manual journals to the accountant and their approvals to the principal, and to no one else', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $draft = screenDraft();
    ActsInSchool::none();

    $drafts = ['books/manual-journals', 'books/manual-journals/new', "books/manual-journals/{$draft->id}/edit"];
    $approvals = 'books/approvals/journals';
    foreach ($drafts as $path) {
        http()->actingAs($accountant)->get("/s/{$a->slug}/{$path}")->assertOk();
    }
    http()->actingAs($accountant)->get("/s/{$a->slug}/{$approvals}")->assertForbidden();

    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    http()->actingAs($principal)->get("/s/{$a->slug}/{$approvals}")->assertOk();
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        foreach ($drafts as $path) {
            http()->actingAs($user)->get("/s/{$a->slug}/{$path}")->assertForbidden();
        }
    }
    foreach ([Role::SchoolAdmin, Role::Facilitator] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($a, $role))->get("/s/{$a->slug}/{$approvals}")->assertForbidden();
    }

    // The nav gives each their own; the principal keeps "Journal approvals" even with approval off and none waiting,
    // like the other approval links (live test M13).
    $nav = fn (User $user): array => ScreenPermissions::navRoutes($a, $user);
    $accountantNav = $nav($accountant);
    expect(in_array('ledger.manual', $accountantNav, true))->toBeTrue()
        ->and(in_array('ledger.approvals.journals', $accountantNav, true))->toBeFalse()
        ->and(in_array('ledger.manual', $nav($principal), true))->toBeFalse()
        ->and(in_array('ledger.approvals.journals', $nav($principal), true))->toBeTrue();
});

it('lists the drafts by status', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    screenDraft(description: 'Waiting draft');
    app(PostManualJournal::class)->handle(screenDraft(description: 'Posted stationery'));

    Livewire::test(DraftIndex::class)->assertSee('Waiting draft')->assertSee('Posted stationery')
        ->set('filterValues.status', 'posted')->assertDontSee('Waiting draft')->assertSee('Posted stationery');
});

it('writes a draft on the line grid with running totals and posts once they agree', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    $form = Livewire::test(DraftForm::class)
        ->set('entryDate', '2026-12-12')
        ->set('description', 'Depreciation for December')
        ->set('lines.0.account', LedgerChart::account('5120')->id)
        ->set('lines.0.side', 'debit')
        ->set('lines.0.amount', '1,500')
        ->set('lines.0.memo', 'Printer paper')
        ->set('lines.1.account', LedgerChart::account('1100')->id)
        ->set('lines.1.side', 'credit')
        ->set('lines.1.amount', '1,200');

    // The totals run as lines are typed; Post waits for them to agree.
    $form->assertViewHas('totals', fn (array $totals): bool => $totals['debit'] === 'Nu. 1,500.00' && $totals['credit'] === 'Nu. 1,200.00' && $totals['difference'] === 'Nu. 300.00' && $totals['balanced'] === false)
        ->assertSeeHtml('wire:click="post" disabled');

    // Saved as it is, unbalanced: work in progress.
    $form->call('save')->assertHasNoErrors();
    $draft = JournalDraft::query()->sole();
    $form->assertRedirect(route('ledger.manual.edit', ['school' => $a, 'draft' => $draft]));
    expect([$draft->description, $draft->status, $draft->lines()->count()])->toBe(['Depreciation for December', JournalDraftStatus::Draft, 2]);

    $edit = Livewire::test(DraftForm::class, ['draft' => $draft]);
    $edit->assertSet('lines.1.amount', '1,200')
        ->set('lines.1.amount', '1,000')
        ->call('addLine')
        ->set('lines.2.account', LedgerChart::account('1010')->id)
        ->set('lines.2.side', 'credit')
        ->set('lines.2.amount', '500')
        ->assertViewHas('totals', fn (array $totals): bool => $totals['balanced'] === true)
        ->assertDontSeeHtml('wire:click="post" disabled');

    // The browser may send the whole grid at once.
    $edit->set('lines', $edit->get('lines'))->assertOk();

    // A line removed, then put back; a blank line is left out.
    $edit->call('addLine');
    $edit->call('removeLine', 3);
    $edit->call('addLine');
    $edit->call('post')->assertHasNoErrors();
    $journal = Journal::query()->sole();
    $edit->assertRedirect(route('ledger.journals.show', ['school' => $a, 'journal' => $journal]));
    expect([$journal->kind, $journal->source_id, $journal->lines()->count()])->toBe([JournalKind::Manual, $draft->id, 3])
        ->and($draft->refresh()->status)->toBe(JournalDraftStatus::Posted);

    // A posted draft opens read only, with a link to its journal; it no longer saves.
    Livewire::test(DraftForm::class, ['draft' => $draft])->assertSee($journal->journal_no)
        ->call('save')->assertHasErrors(['formError']);
});

it('shows no difference on an empty journal, and an amount that is not one at once, left out of the totals in words (live test M11, M13)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    $form = Livewire::test(DraftForm::class);
    $form->assertDontSee(__('ledger.manual.difference', ['amount' => 'Nu. 0.00']))
        ->assertViewHas('totals', fn (array $totals): bool => $totals['empty'] && ! $totals['balanced']);

    $form->set('lines.0.amount', '1,5o0')->assertSee(__('ui.money.totals_leave_out'))
        ->assertHasErrors(['lines.0.amount' => __('ui.money.invalid')]);
    $form->assertViewHas('totals', fn (array $totals): bool => $totals['unreadable'] && ! $totals['empty']);
    $form->set('lines.0.amount', '1,500')->assertDontSee(__('ui.money.totals_leave_out'))
        ->assertSee(__('ledger.manual.difference', ['amount' => 'Nu. 1,500.00']))->assertHasNoErrors();
    expect(JournalDraft::query()->count())->toBe(0);
});

it('shows a refusal under its line or above the form', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    Livewire::test(DraftForm::class)->set('entryDate', '2026-12-12')->set('description', 'A journal')
        ->set('lines.0.account', LedgerChart::account('5120')->id)->set('lines.0.amount', 'abc')
        ->call('save')->assertHasErrors(['lines.0.amount']);
    Livewire::test(DraftForm::class)->set('entryDate', '2026-12-12')->set('description', 'A journal')
        ->set('lines.0.amount', '100')
        ->call('save')->assertHasErrors(['lines.0.account']);
    Livewire::test(DraftForm::class)->set('entryDate', '2026-12-12')->set('description', ' ')
        ->set('lines.0.account', LedgerChart::account('5120')->id)->set('lines.0.amount', '100')
        ->call('save')->assertHasErrors(['description']);

    // A post that does not balance says so above the form, and a new journal is not saved (live test M10).
    Livewire::test(DraftForm::class)->set('entryDate', '2026-12-12')->set('description', 'A journal')
        ->set('lines.0.account', LedgerChart::account('5120')->id)->set('lines.0.amount', '100')
        ->call('post')->assertHasErrors(['formError']);
    expect(JournalDraft::query()->count())->toBe(0);
});

it('leaves no draft behind when a new journal\'s post or submit is refused; a saved draft keeps its edits (live test M10)', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $approval = function (bool $on) use ($a, $accountant, $principal): void {
        ActsInSchool::signedIn($a, $principal);
        app(SaveSetting::class)->handle(JournalDraft::NEEDS_APPROVAL_SETTING, $on);
        ActsInSchool::signedIn($a, $accountant);
    };
    $audits = AuditEvent::query()->count();
    $typed = fn (string $date) => Livewire::test(DraftForm::class)->set('entryDate', $date)->set('description', 'Accrued audit fee')
        ->set('lines.0.account', LedgerChart::account('5120')->id)->set('lines.0.side', 'debit')->set('lines.0.amount', '400')
        ->set('lines.1.account', LedgerChart::account('1100')->id)->set('lines.1.side', 'credit')->set('lines.1.amount', '400');

    // Dated after today: Post is refused under the date, and nothing is saved or audited.
    $typed('2026-12-25')->call('post')->assertSet('draftId', '')->assertHasErrors(['entryDate']);
    expect(JournalDraft::query()->count())->toBe(0)->and(AuditEvent::query()->count())->toBe($audits);

    // With approval on, Submit is refused the same way.
    $approval(true);
    $audits = AuditEvent::query()->count();
    $typed('2026-12-25')->call('submit')->assertSet('draftId', '')->assertHasErrors(['entryDate']);
    expect(JournalDraft::query()->count())->toBe(0)->and(AuditEvent::query()->count())->toBe($audits);
    $approval(false);

    // A draft already saved keeps the edits when its post is refused, as before.
    $typed('2026-12-12')->call('save')->assertHasNoErrors();
    $draft = JournalDraft::query()->sole();
    Livewire::test(DraftForm::class, ['draft' => $draft])->set('entryDate', '2026-12-25')->set('description', 'Accrued audit fee, December')
        ->call('post')->assertHasErrors(['entryDate']);
    expect($draft->refresh()->description)->toBe('Accrued audit fee, December')->and(JournalDraft::query()->count())->toBe(1);
});

it('refuses a tampered draft id and another school\'s draft', function (): void {
    [$a, $b] = twoSchools();
    feesBooksOf($a);
    $mine = screenDraft();
    $accountantB = feesBooksOf($b);
    $theirs = screenDraft();
    ActsInSchool::none();

    ActsInSchool::signedIn($b, $accountantB);
    expect(fn () => Livewire::test(DraftForm::class, ['draft' => $theirs])->set('draftId', $mine->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    http()->actingAs($accountantB)->get("/s/{$b->slug}/books/manual-journals/{$mine->id}/edit")->assertNotFound();
});

it('reverses a manual journal from its page with a reason, and a viewer may not', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $ref = app(PostManualJournal::class)->handle(screenDraft());
    $fromDocument = Postings::post(Postings::request([Postings::line('5220', Side::Debit, 1_000), Postings::line('1100', Side::Credit, 1_000)], '2026-12-05'));

    // Reverse is offered on a manual journal, not on one from a document.
    Livewire::test(JournalShow::class, ['journal' => Journal::query()->findOrFail($fromDocument->id)])->assertDontSee(__('ledger.reverse.button'));
    $page = Livewire::test(JournalShow::class, ['journal' => Journal::query()->findOrFail($ref->id)])->assertSee(__('ledger.reverse.button'));

    // A viewer (the principal) may neither open the dialog nor confirm one opened by the accountant.
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $principal);
    Livewire::test(JournalShow::class, ['journal' => Journal::query()->findOrFail($ref->id)])->assertDontSee(__('ledger.reverse.button'))
        ->call('askReverse')->assertForbidden();
    ActsInSchool::signedIn($a, $accountant);
    $opened = Livewire::test(JournalShow::class, ['journal' => Journal::query()->findOrFail($ref->id)])->call('askReverse')->set('reason', 'Entered twice');
    ActsInSchool::signedIn($a, $principal);
    $opened->call('confirmReverse')->assertForbidden();
    expect(Journal::query()->where('kind', JournalKind::Reversal)->count())->toBe(0);

    ActsInSchool::signedIn($a, $accountant);
    $page->call('askReverse')->call('confirmReverse')->assertHasErrors(['reason']);
    $page->call('askReverse')->set('reason', 'Entered twice')->call('confirmReverse')->assertHasNoErrors();
    $reversal = Journal::query()->where('kind', JournalKind::Reversal)->sole();
    $page->assertRedirect(route('ledger.journals.show', ['school' => $a, 'journal' => $reversal]));
    Livewire::test(JournalShow::class, ['journal' => Journal::query()->findOrFail($ref->id)])->assertDontSee(__('ledger.reverse.button'));
});

it('submits with approval on; the principal approves or rejects; a rejected draft is copied to a new one', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $principal);
    app(SaveSetting::class)->handle(JournalDraft::NEEDS_APPROVAL_SETTING, true);
    ActsInSchool::signedIn($a, $accountant);
    $first = screenDraft(description: 'First journal');
    $second = screenDraft(description: 'Second journal');

    // With approval on, the draft offers Submit, not Post.
    Livewire::test(DraftForm::class, ['draft' => $first])->assertDontSeeHtml('wire:click="post"')
        ->call('submit')->assertHasNoErrors();
    Livewire::test(DraftForm::class, ['draft' => $second])->call('submit')->assertHasNoErrors();
    expect($first->refresh()->status)->toBe(JournalDraftStatus::Submitted);

    ActsInSchool::signedIn($a, $principal);
    $inbox = Livewire::test(JournalApprovals::class)->assertSee('First journal')->assertSee('Second journal')->assertSee('5120');
    // Each decision says so; with none left the inbox says nothing is waiting (live test M9).
    $inbox->call('runRowAction', 'approve_journal', $first->id)->assertSee(__('ui.table.approved'));
    $inbox->call('runRowAction', 'reject_journal', $second->id, 'Wrong account')->assertSee(__('ui.table.rejected'));
    expect([$first->refresh()->status, $second->refresh()->status])->toBe([JournalDraftStatus::Approved, JournalDraftStatus::Rejected]);
    Livewire::test(JournalApprovals::class)->assertDontSee('First journal')->assertDontSee('Second journal')->assertSee(__('ui.table.nothing_waiting'));

    // The approved one posts; the rejected one is read only with its reason, and is copied to a new draft.
    ActsInSchool::signedIn($a, $accountant);
    Livewire::test(DraftForm::class, ['draft' => $first])->call('post')->assertHasNoErrors();
    expect($first->refresh()->status)->toBe(JournalDraftStatus::Posted);
    $rejected = Livewire::test(DraftForm::class, ['draft' => $second])->assertSee('Wrong account')->call('copy');
    $copy = JournalDraft::query()->where('status', JournalDraftStatus::Draft)->sole();
    $rejected->assertRedirect(route('ledger.manual.edit', ['school' => $a, 'draft' => $copy]));
    expect($copy->description)->toBe('Second journal');

    // The accountant never decides: the inbox lists nothing for them, and its actions refuse them.
    app(SubmitJournalDraft::class)->handle($copy);
    Livewire::test(JournalApprovals::class)->assertDontSee('Second journal')
        ->call('runRowAction', 'approve_journal', $copy->id)->assertForbidden();
    expect($copy->refresh()->status)->toBe(JournalDraftStatus::Submitted);
});

it('lists in the inbox only what was submitted', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    screenDraft(description: 'A plain draft');
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));

    Livewire::test(JournalApprovals::class)->assertOk()->assertDontSee('A plain draft');
});

it('sends a draft with a line on a control account to the principal, whose approval is the override; the principal reverses it', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $accountant);
    $pema = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji']);

    // The accountant may pick fees receivable, and is told it goes for approval; Send for approval, not Post.
    $form = Livewire::test(DraftForm::class)->assertDontSee(__('ledger.manual.control_note'))
        ->set('entryDate', '2026-12-12')->set('description', 'Old books carried it')
        ->set('lines.0.account', LedgerChart::account('1200')->id)->set('lines.0.amount', '500')
        ->set('lines.1.account', LedgerChart::account('4290')->id)->set('lines.1.amount', '500')
        ->assertSee(__('ledger.manual.control_note'))
        ->assertSeeHtml('wire:click="submit"')->assertDontSeeHtml('wire:click="post"');
    $form->call('submit')->assertHasErrors(['formError']);
    $form->set('lines.0.party', $pema->id)->set('overrideReason', 'The old books carried it')->call('submit')->assertHasNoErrors();
    $draft = JournalDraft::query()->sole();
    expect($draft->status)->toBe(JournalDraftStatus::Submitted);

    // The principal sees it in the nav and the inbox, with the reason, and approves.
    ActsInSchool::signedIn($a, $principal);
    expect(in_array('ledger.approvals.journals', ScreenPermissions::navRoutes($a, $principal), true))->toBeTrue();
    Livewire::test(JournalApprovals::class)->assertSee('The old books carried it')->call('runRowAction', 'approve_journal', $draft->id);

    // The accountant posts; the reversal is the principal's alone, from the journal's page.
    ActsInSchool::signedIn($a, $accountant);
    Livewire::test(DraftForm::class, ['draft' => $draft])->assertSee('Pema Dorji')->call('post')->assertHasNoErrors();
    $journal = Journal::query()->where('kind', JournalKind::Manual)->sole();
    Livewire::test(JournalShow::class, ['journal' => $journal])->assertDontSee(__('ledger.reverse.button'))->call('askReverse')->assertForbidden();
    ActsInSchool::signedIn($a, $principal);
    Livewire::test(JournalShow::class, ['journal' => $journal])->assertSee(__('ledger.reverse.button'))
        ->call('askReverse')->set('reason', 'Wrong student')->call('confirmReverse')->assertHasNoErrors();
    expect(Journal::query()->where('kind', JournalKind::Reversal)->count())->toBe(1);
});

it('discards a draft from its page with a reason, and offers it only while it may be (phase L review I2b)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $draft = screenDraft('Entered by mistake');

    // A draft offers Discard; the dialog wants a reason, then the draft is discarded and shown so, read only.
    $form = Livewire::test(DraftForm::class, ['draft' => $draft]);
    $form->assertSeeHtml('wire:click="askDiscard"')
        ->call('askDiscard')->assertSee(__('ledger.manual.discard_confirm'))
        ->call('confirmDiscard')->assertHasErrors(['reason']);
    expect($draft->refresh()->status)->toBe(JournalDraftStatus::Draft);
    $form->set('reason', 'Entered twice')->call('confirmDiscard')->assertHasNoErrors();
    $form->assertRedirect(route('ledger.manual.edit', ['school' => $a, 'draft' => $draft->id]));
    expect($draft->refresh()->status)->toBe(JournalDraftStatus::Discarded);
    Livewire::test(DraftForm::class, ['draft' => $draft])->assertSee(__('ledger.manual.state.discarded'))
        // The reason given is shown with it (Phase L carry).
        ->assertSee(__('ledger.manual.state.discarded_reason', ['reason' => 'Entered twice']))
        ->assertDontSeeHtml('wire:click="askDiscard"')->assertDontSeeHtml('wire:click="post"');

    // The list shows it as discarded, and filters by it.
    Livewire::test(DraftIndex::class)->assertSee(__('ledger.manual.status.discarded'))
        ->set('filterValues.status', 'discarded')->assertSee('Entered by mistake');

    // A posted draft offers no Discard.
    $posted = screenDraft('Posted stationery');
    app(PostManualJournal::class)->handle($posted);
    Livewire::test(DraftForm::class, ['draft' => $posted])->assertDontSeeHtml('wire:click="askDiscard"');
});

it('shows the approver whose balance each line moves, its note, and everyone who made the draft (phase L review I3)', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $colleague = ActsInSchool::userWithRole($a, Role::Accountant);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    User::query()->whereKey($accountant->id)->update(['display_name' => 'Tashi Accountant']);
    User::query()->whereKey($colleague->id)->update(['display_name' => 'Dorji Colleague']);
    ActsInSchool::signedIn($a, $colleague);
    $pema = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => '2026-014']);
    $lines = [ManualJournals::line('1200', Side::Debit, 50_000, new PartyRef(PartyKind::Student, $pema->id), 'Old books arrears'), ManualJournals::line('4290', Side::Credit, 50_000)];
    $draft = ManualJournals::draft($lines, '2026-12-10', override: 'The old books carried it');
    ActsInSchool::signedIn($a, $accountant->refresh());
    $draft = ManualJournals::draft($lines, '2026-12-10', override: 'The old books carried it', draft: $draft);
    app(SubmitJournalDraft::class)->handle($draft);

    ActsInSchool::signedIn($a, $principal);
    Livewire::test(JournalApprovals::class)
        ->assertSee('Pema Dorji (2026-014)')
        ->assertSee('Old books arrears')
        ->assertSee('Tashi Accountant')
        ->assertSee('Dorji Colleague');
});

it('finds a staff member with no balance on salaries payable by name, from the options the page shows (phase L review I1)', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $karma = Staff::factory()->create(['name' => 'Karma Wangdi', 'staff_no' => 'ST-07']);
    Staff::factory()->create(['name' => 'Dechen Lhamo']);
    ActsInSchool::signedIn($a, $accountant);

    // Nobody holds a balance on 2300 yet, so the picker offers no one until a name is typed.
    $form = Livewire::test(DraftForm::class)
        ->set('entryDate', '2026-11-01')->set('description', 'Salaries owed at the switch-over')
        ->set('lines.0.account', LedgerChart::account('3900')->id)->set('lines.0.amount', '12000')
        ->set('lines.1.account', LedgerChart::account('2300')->id)->set('lines.1.amount', '12000')
        ->assertSeeHtml('wire:model.live.debounce.300ms="lines.1.find"')
        ->assertDontSeeHtml('<option value="'.$karma->id.'"');
    $form->set('lines.1.find', 'karma')
        ->assertSeeHtml('<option value="'.$karma->id.'">Karma Wangdi (ST-07)</option>')
        ->assertDontSee('Dechen Lhamo');

    // Picked from what the page offered, the draft goes to the principal with the staff member as its party.
    $form->set('lines.1.party', $karma->id)->set('overrideReason', 'Owed at the switch-over')->call('submit')->assertHasNoErrors();
    $draft = JournalDraft::query()->sole();
    expect($draft->status)->toBe(JournalDraftStatus::Submitted)
        ->and($draft->lines()->where('party_id', $karma->id)->exists())->toBeTrue();

    // The chosen party stays offered when the draft opens again.
    Livewire::test(DraftForm::class, ['draft' => $draft])->assertSee('Karma Wangdi (ST-07)');
});

it('warns the accountant and the approver when a line moves what a student or supplier owes, not for staff (phase L review I4)', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $accountant);
    $pema = Student::factory()->create();

    // Salaries payable (staff) is tied to nothing: the control note only.
    $form = Livewire::test(DraftForm::class)
        ->set('lines.0.account', LedgerChart::account('3900')->id)->set('lines.1.account', LedgerChart::account('2300')->id)
        ->assertSee(__('ledger.manual.control_note'))->assertDontSee(__('ledger.manual.tied_warning'));
    // Fees receivable is tied to the students' fee accounts: the warning too.
    $form->set('lines.1.account', LedgerChart::account('1200')->id)->assertSee(__('ledger.manual.tied_warning'));

    $draft = ManualJournals::draft([ManualJournals::line('1200', Side::Debit, 50_000, new PartyRef(PartyKind::Student, $pema->id)), ManualJournals::line('4290', Side::Credit, 50_000)], '2026-12-10', override: 'Old books');
    app(SubmitJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($a, $principal);
    Livewire::test(JournalApprovals::class)->call('askRowAction', 'approve_journal', $draft->id)
        ->assertSee(__('ledger.manual.approve_confirm'))->assertSee(__('ledger.manual.tied_warning'));
});

it('shows on the read-only draft page why an approved draft cannot be posted once its month is closed (phase L carry)', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $principal);
    app(SaveSetting::class)->handle(JournalDraft::NEEDS_APPROVAL_SETTING, true);
    ActsInSchool::signedIn($a, $accountant);
    $draft = screenDraft(description: 'Approved, then its month closed');
    app(SubmitJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($a, $principal);
    app(ApproveJournalDraft::class)->handle($draft->refresh());
    ActsInSchool::signedIn($a, $accountant);
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-12-01')->sole());

    // Post is offered on the read-only page; its refusal shows there, above the buttons, never on a field it lacks.
    $page = Livewire::test(DraftForm::class, ['draft' => $draft])->call('post');
    $page->assertHasErrors('formError');
    $page->assertSee(__('ledger.period_closed'));
    expect($draft->refresh()->status)->toBe(JournalDraftStatus::Approved);
});
