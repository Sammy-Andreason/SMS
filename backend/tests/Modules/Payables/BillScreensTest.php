<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Actions\SaveBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Livewire\Approvals\Bills as BillApprovalsScreen;
use App\Modules\Payables\Livewire\Bills\Form as BillForm;
use App\Modules\Payables\Livewire\Bills\Index as BillIndex;
use App\Modules\Payables\Livewire\Bills\Show as BillShow;
use App\Modules\Payables\Livewire\Suppliers\Index as SupplierIndex;
use App\Modules\Payables\Models\Bill;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Ui\SourceLinks;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\FeeConcessions;
use Tests\Support\LedgerChart;
use Tests\Support\ScreenPermissions;

/*
 * The bill screens (design 7.2; plan E2a): the bills by status, supplier and due date with what each still owes; the
 * form with its photo and lines by account; the bill's page with its photo and its journal; and the principal's
 * approvals, the bill with its photo, Approve and Reject with a reason. The accountant's (payables.bill.manage); the
 * approvals the principal's (payables.bill.approve); never a facilitator's (Review Focus 10).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('shows the bills to the accountant and their approvals to the principal, and to no one else', function (): void {
    [$a] = twoSchools();
    [, $accountant] = Bills::books($a);
    $bill = Bills::draft(Bills::supplier());
    ActsInSchool::none();

    $bills = ['payables/bills', 'payables/bills/new', "payables/bills/{$bill->id}/edit", "payables/bills/{$bill->id}"];
    foreach ($bills as $path) {
        http()->actingAs($accountant)->get("/s/{$a->slug}/{$path}")->assertOk();
    }
    http()->actingAs($accountant)->get("/s/{$a->slug}/payables/approvals")->assertForbidden();

    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    http()->actingAs($principal)->get("/s/{$a->slug}/payables/approvals")->assertOk();
    // A bill's own page is read by whoever sees the payables books (E2b: the principal voids an approved bill there);
    // the list and the form stay the accountant's.
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        foreach ($bills as $path) {
            $response = http()->actingAs($user)->get("/s/{$a->slug}/{$path}");
            $path === "payables/bills/{$bill->id}" && $role !== Role::Facilitator ? $response->assertOk() : $response->assertForbidden();
        }
    }
    foreach ([Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($a, $role))->get("/s/{$a->slug}/payables/approvals")->assertForbidden();
    }

    // The nav: the accountant's Payables entry is current on the bill pages; the principal has the approvals.
    $nav = fn (User $user): array => ScreenPermissions::navRoutes($a, $user);
    expect(in_array('payables.approvals', $nav($principal), true))->toBeTrue()
        ->and(in_array('payables.approvals', $nav($accountant), true))->toBeFalse()
        ->and(in_array('payables.start', $nav($accountant), true))->toBeTrue();
});

it('writes a bill with its photo and lines, and submits it', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier('Druk Stationers', 30);

    $form = Livewire::test(BillForm::class)
        ->set('supplier', $druk->id)
        ->set('supplierBillNo', 'INV-7')
        ->set('billDate', '2026-11-12')
        ->set('description', 'Paper and a repair')
        ->set('lines.0.account', LedgerChart::account('5120')->id)
        ->set('lines.0.description', 'Printer paper')
        ->set('lines.0.amount', '4,500')
        ->call('addLine')
        ->set('lines.1.account', LedgerChart::account('5230')->id)
        ->set('lines.1.description', 'Roof repair')
        ->set('lines.1.amount', '8000')
        ->set('photo', Bills::photo());

    // The total runs as lines are typed.
    $form->assertViewHas('total', 'Nu. 12,500.00');
    $form->call('save')->assertHasNoErrors();
    $bill = Bill::query()->sole();
    $form->assertRedirect(route('payables.bills.show', ['school' => $a, 'bill' => $bill]));
    expect([$bill->status, $bill->supplier_bill_no, $bill->due_on->toDateString(), $bill->lines()->count(), $bill->photo_file_id !== null])
        ->toBe([BillStatus::Draft, 'INV-7', '2026-12-12', 2, true]);

    // Opened again: the lines as saved; submitted above the limit, it waits.
    $edit = Livewire::test(BillForm::class, ['bill' => $bill])->assertSet('lines.1.amount', '8,000');
    $edit->call('submit')->assertHasNoErrors();
    expect($bill->refresh()->status)->toBe(BillStatus::Submitted);

    // No longer a draft: the form saves nothing.
    Livewire::test(BillForm::class, ['bill' => $bill])->call('save')->assertHasErrors(['formError']);
});

it('says at once that a line amount is not one, and its total says it leaves it out (review minor 8, live test M11)', function (): void {
    [$a] = twoSchools();
    Bills::books($a);

    $form = Livewire::test(BillForm::class)
        ->set('lines.0.account', LedgerChart::account('5120')->id)->set('lines.0.amount', '4,500')
        ->call('addLine')->set('lines.1.account', LedgerChart::account('5230')->id);
    $form->set('lines.1.amount', '8,0o0');
    $form->assertHasErrors(['lines.1.amount' => __('ui.money.invalid')]);
    $form->assertSee(__('ui.money.totals_leave_out'));
    $form->assertViewHas('totalUnreadable', true);
    $form->set('lines.1.amount', '8,000');
    $form->assertHasNoErrors();
    $form->assertDontSee(__('ui.money.totals_leave_out'));
    $form->assertViewHas('total', 'Nu. 12,500.00');
    expect(Bill::query()->count())->toBe(0);
});

it('shows a refusal under its field or line', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $first = Bills::draft($druk, number: 'INV-1');

    $form = fn () => Livewire::test(BillForm::class)->set('supplier', $druk->id)->set('billDate', '2026-11-12')->set('description', 'Paper')
        ->set('lines.0.account', LedgerChart::account('5120')->id)->set('lines.0.description', 'Paper');
    $form()->set('lines.0.amount', 'abc')->call('save')->assertHasErrors(['lines.0.amount']);
    $form()->set('lines.0.amount', '100')->set('billDate', 'soon')->call('save')->assertHasErrors(['billDate']);
    $form()->set('lines.0.amount', '100')->set('supplier', '')->call('save')->assertHasErrors(['supplier']);
    // A number the supplier's bill already has: refused, with a link to that bill.
    $duplicate = $form()->set('lines.0.amount', '100')->set('supplierBillNo', 'INV-1');
    $duplicate->call('save')->assertHasErrors(['supplierBillNo']);
    $duplicate->assertSee(route('payables.bills.show', ['school' => $a, 'bill' => $first]));
    // A submit without a photo says so under the photo, and a new bill refused at submit is not saved (live test M10).
    $form()->set('lines.0.amount', '100')->assertSee(__('payables.bill.photo_needed_to_submit'))
        ->call('submit')->assertSet('billId', '')->assertHasErrors(['photo']);
    expect(Bill::query()->count())->toBe(1);

    // A bill already saved keeps its edits when its submit is refused.
    $saved = Bills::draft($druk, number: 'INV-2', photo: false);
    Livewire::test(BillForm::class, ['bill' => $saved])->set('description', 'Paper for the office')->call('submit')->assertHasErrors(['photo']);
    expect($saved->refresh()->description)->toBe('Paper for the office');
});

it('lists the bills by status and supplier with what each owes, and the suppliers with what they are owed', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $tashi = Bills::supplier('Tashi Hardware');
    Bills::submitted($druk, 4_500, 'INV-1');
    Bills::submitted($tashi, 6_000, 'T-9');
    Bills::draft($druk, number: 'INV-2', description: 'Still a draft');

    Livewire::test(BillIndex::class)->assertSee('INV-1')->assertSee('T-9')->assertSee('Still a draft')->assertSee('Nu. 4,500.00')
        ->set('filterValues.status', 'draft')->assertDontSee('T-9')->assertSee('Still a draft')
        ->set('filterValues.status', '')->set('filterValues.supplier', $tashi->id)->assertSee('T-9')->assertDontSee('INV-1');

    Livewire::test(SupplierIndex::class)->assertSee('Nu. 4,500.00')->assertSee('Nu. 6,000.00');
});

it('shows a bill with its photo and its journal, and copies a rejected one', function (): void {
    [$a] = twoSchools();
    [, $accountant] = Bills::books($a);
    $druk = Bills::supplier();
    $approved = Bills::submitted($druk, 4_500, 'INV-1');
    $journal = Journal::query()->where('source_id', $approved->id)->sole();

    $page = Livewire::test(BillShow::class, ['bill' => $approved])->assertSee('INV-1')->assertSee($journal->journal_no)->assertSee('Printer paper');
    // A PDF photo is not drawn in the page: Open the photo opens it in a new tab, shown by the browser (live test M6).
    $page->assertDontSeeHtml('<img');
    $page->call('openPhoto')->assertDispatched('ui-open-tab', fn (string $name, array $params): bool => str_contains(is_string($params['url'] ?? null) ? $params['url'] : '', 'inline=1'));

    // The journal links back to the bill (manifest sourceLinks), for whoever may open the bill.
    expect(app(SourceLinks::class)->for('payables.bill', $approved->id)['url'] ?? null)->toBe(route('payables.bills.show', ['school' => $a, 'bill' => $approved]));

    $rejected = app(SubmitBill::class)->handle(Bills::draft($druk, [Bills::line('5120', 30_000)], number: 'INV-3'));
    Bills::principal($a);
    app(RejectBill::class)->handle($rejected, 'Wrong supplier');
    ActsInSchool::signedIn($a, $accountant);
    $copy = Livewire::test(BillShow::class, ['bill' => $rejected])->assertSee('Wrong supplier');

    // An account archived since keeps its name on the bills that used it (review m6).
    $draft = Bills::draft($druk, [Bills::line('5130', 300, 'Sports day')], number: 'INV-4');
    app(ArchiveAccount::class)->handle(LedgerChart::account('5130'));
    Livewire::test(BillShow::class, ['bill' => $draft])->assertSee('5130 Activities and events');
    $copy->call('copy')->assertHasNoErrors();
    $new = Bill::query()->where('status', BillStatus::Draft)->where('supplier_bill_no', 'INV-3')->sole();
    $copy->assertRedirect(route('payables.bills.edit', ['school' => $a, 'bill' => $new]));
});

it('lets the principal approve or reject a bill waiting, with its photo, and never one they made', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $big = Bills::submitted($druk, 40_000, 'INV-1');
    $other = Bills::submitted($druk, 50_000, 'INV-2');
    Bills::principal($a);

    $screen = Livewire::test(BillApprovalsScreen::class)->assertSee('INV-1')->assertSee('INV-2')->assertSee('Druk Stationers')->assertSee('Nu. 40,000.00');
    // The photo opens in a new tab, shown by the browser (live test M6).
    $screen->call('runRowAction', 'photo_bill', $big->id)->assertDispatched('ui-open-tab', fn (string $name, array $params): bool => str_contains(is_string($params['url'] ?? null) ? $params['url'] : '', 'inline=1'));

    // Each decision says so (live test M9); once none waits, the list says nothing is waiting, not "nothing matches".
    Livewire::test(BillApprovalsScreen::class)->call('runRowAction', 'approve_bill', $big->id)->assertSee(__('ui.table.approved'))->assertHasNoErrors();
    expect($big->refresh()->status)->toBe(BillStatus::Approved);
    $after = Livewire::test(BillApprovalsScreen::class);
    $after->call('runRowAction', 'reject_bill', $other->id, 'Wrong supplier on it')->assertSee(__('ui.table.rejected'))->assertHasNoErrors();
    $after->assertDontSee('INV-1')->assertDontSee('INV-2')
        ->assertSee(__('ui.table.nothing_waiting'))->assertDontSee(__('ui.table.empty_body'));
    // A search from the address (the list has no search box): the kit's empty title, and no "clear the filters" on a
    // list that has none (pilot browser test, Minor 11).
    $after->set('search', 'INV-9')->assertSee(__('ui.table.empty_title'))->assertDontSee(__('ui.table.empty_body'))->assertDontSee(__('ui.table.nothing_waiting'));
    expect([$other->refresh()->status, $other->decision_reason])->toBe([BillStatus::Rejected, 'Wrong supplier on it']);

    // A colleague holding both roles never sees a bill they submitted, and may not decide it from here either.
    $both = FeeConcessions::userWith($a, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($a, $both);
    $own = Bills::submitted($druk, 60_000, 'INV-3');
    $mine = Livewire::test(BillApprovalsScreen::class);
    $mine->assertDontSee('INV-3');
    $mine->call('runRowAction', 'approve_bill', $own->id)->assertNotFound();
    expect($own->refresh()->status)->toBe(BillStatus::Submitted);
});

it('shows a picture photo inside the bill page, with a link to the full file in a new tab (live test M6)', function (): void {
    Bills::books();
    $png = UploadedFile::fake()->image('bill.png', 40, 30);
    $bill = app(SaveBill::class)->handle(null, Bills::supplier()->id, 'INV-7', CarbonImmutable::parse('2026-11-10'), null, 'Stationery', [['expense_account_id' => LedgerChart::account('5120')->id, 'description' => 'Paper', 'amount' => Money::ngultrum(100)]], $png);

    Livewire::test(BillShow::class, ['bill' => $bill])
        ->assertSeeHtml('<img')->assertSeeHtml('inline=1')->assertSeeHtml('target="_blank"');
});

it('refuses a tampered bill id and another school\'s bill', function (): void {
    [$a, $b] = twoSchools();
    Bills::books($a);
    $mine = Bills::draft(Bills::supplier());
    [, $accountantB] = Bills::books($b);
    $theirs = Bills::draft(Bills::supplier());
    ActsInSchool::none();

    ActsInSchool::signedIn($b, $accountantB);
    expect(fn () => Livewire::test(BillForm::class, ['bill' => $theirs])->set('billId', $mine->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    http()->actingAs($accountantB)->get("/s/{$b->slug}/payables/bills/{$mine->id}/edit")->assertNotFound();
    http()->actingAs($accountantB)->get("/s/{$b->slug}/payables/bills/{$mine->id}")->assertNotFound();
});
