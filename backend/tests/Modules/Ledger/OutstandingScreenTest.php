<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Livewire\OutstandingItems;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;

/*
 * The outstanding cheques and deposits screen (Phase F review I-3): a bank's statement balance at switch-over and its
 * outstanding items, with the working against the bank's opening figure; Record, and Void of a list standing. The
 * accountant's (ledger.journal.post), as the opening balances; linked from them.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('is the accountant\'s, linked from the opening balances', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    ActsInSchool::none();

    http()->actingAs($accountant)->get("/s/{$a->slug}/books/opening")->assertOk()->assertSee(__('ledger.opening.outstanding_link'));
    http()->actingAs($accountant)->get("/s/{$a->slug}/books/opening/outstanding")->assertOk()->assertSee(__('ledger.outstanding.title'));
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($a, $role))->get("/s/{$a->slug}/books/opening/outstanding")->assertForbidden();
    }
});

it('records a bank\'s outstanding items with the working, shows them, and voids them', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $bank = LedgerChart::account('1100')->id;
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => $bank, 'side' => Side::Debit, 'amount' => Money::ngultrum(100_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(100_000)],
    ]);

    $screen = Livewire::test(OutstandingItems::class)->assertSet('bank', $bank)
        ->set('statement', '104,500')
        ->set('items.0.date', '2026-10-28')->set('items.0.reference', 'CHQ-1001')->set('items.0.description', 'Cheque to a supplier')->set('items.0.amount', '5,000')
        ->call('addItem')
        ->set('items.1.date', '2026-10-31')->set('items.1.description', 'Fees banked')->set('items.1.direction', 'in')->set('items.1.amount', '400')
        ->assertSee(__('ledger.outstanding.working', ['worked' => 'Nu. 99,900.00', 'figure' => 'Nu. 100,000.00']));

    // Not tied: refused under the statement balance, nothing recorded.
    $screen->call('record')->assertHasErrors(['statement']);
    expect(OutstandingList::query()->count())->toBe(0);

    // An item with no date is refused under it.
    $screen->set('items.1.amount', '500')->set('items.1.date', '')->call('record')->assertHasErrors(['items.1.date']);

    $screen->set('items.1.date', '2026-10-31')->assertSee(__('ledger.outstanding.working_ties', ['worked' => 'Nu. 100,000.00']));
    $screen->call('record')->assertHasNoErrors();
    $screen->assertSee(__('ledger.outstanding.statement_shown', ['amount' => 'Nu. 104,500.00']))->assertSee('CHQ-1001');
    expect(OutstandingItem::query()->count())->toBe(2);

    // Void, with a reason in the dialog.
    $screen->call('askVoid')->assertSet('asking', 'void');
    $screen->call('confirmVoid')->assertHasErrors(['reason']);
    $screen->set('reason', 'Typed on the wrong bank');
    $screen->call('confirmVoid')->assertHasNoErrors();
    $screen->assertSet('asking', '');
    expect(OutstandingList::query()->sole()->voided_at)->not->toBeNull();
});
