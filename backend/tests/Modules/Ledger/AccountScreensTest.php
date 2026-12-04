<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\SaveAccount;
use App\Modules\Ledger\Actions\SetMapping;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Livewire\Accounts\Form as AccountForm;
use App\Modules\Ledger\Livewire\Accounts\Index as AccountIndex;
use App\Modules\Ledger\Livewire\Mappings;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\ChartReads;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Money\Money;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

beforeEach(function (): void {
    // feesBooksOf() switches over on 1 November 2026, which must not be after today.
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('only the accountant may change the chart', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $account = LedgerChart::account('1400');
    ActsInSchool::none();

    foreach (['books/accounts', 'books/accounts/new', "books/accounts/{$account->id}/edit", 'books/mappings'] as $path) {
        http()->actingAs($accountant)->get("/s/{$a->slug}/{$path}")->assertOk();
    }

    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        foreach (['books/accounts', 'books/accounts/new', "books/accounts/{$account->id}/edit", 'books/mappings'] as $path) {
            http()->actingAs($user)->get("/s/{$a->slug}/{$path}")->assertForbidden();
        }

        // The Actions refuse them too, whatever screen calls them.
        $role === Role::Support ? ActsInSchool::asSupport($a, $user) : ActsInSchool::signedIn($a, $user);
        expect(fn () => app(SaveAccount::class)->handle(null, '5700', 'Events', AccountType::Expense, null, false, null))->toThrow(AuthorizationException::class)
            ->and(fn () => app(SetMapping::class)->handle('banking.charges', LedgerChart::account('5490')->id))->toThrow(AuthorizationException::class)
            ->and(LedgerAccount::query()->where('code', '5700')->exists())->toBeFalse()
            ->and(AccountMapping::query()->where('mapping_key', 'banking.charges')->sole()->account_id)->toBe(LedgerChart::account('5460')->id);
        ActsInSchool::none();
    }
});

it('shows the chart as a tree, with each account\'s balance today', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 50000), Postings::line('4290', Side::Credit, 50000)], '2026-11-10'));
    // A later date is not yet in today's balance.
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 700), Postings::line('4210', Side::Credit, 700)], '2026-11-20'));
    // An account added under a group with a code that sorts elsewhere still sits under its group.
    app(SaveAccount::class)->handle(null, '4900', 'Hall hire', AccountType::Income, LedgerChart::account('4200')->id, true, CashFlowActivity::Operating);

    // (Codes as keys would turn into ints, so the order is kept apart.)
    $rows = [];
    $codes = [];
    foreach (ChartReads::tree() as $row) {
        $codes[] = $row['account']->code;
        $rows[$row['account']->code] = [$row['depth'], $row['balance']->chhetrum];
    }

    // By code, each account under its group; a group's balance is its accounts' (each by its normal side).
    expect(array_slice($codes, 0, 5))->toBe(['1000', '1010', '1020', '1100', '1200'])
        ->and($rows)->toMatchArray(['1000' => [0, 50000], '1010' => [1, 50000], '4200' => [0, 50000], '4290' => [1, 50000], '4210' => [1, 0], '4900' => [1, 0]])
        ->and(array_search('4900', $codes, true))->toBe(array_search('4290', $codes, true) + 1)
        ->and(count($rows))->toBe(LedgerAccount::query()->count());

    Livewire::test(AccountIndex::class)
        ->assertOk()
        ->assertSeeInOrder(['1000', 'Cash and bank', '1010', 'Cash on hand', Money::chhetrum(50000)->format(), '1020', 'Petty cash'])
        ->assertSee(__('ledger.money_kind.petty_cash'))
        ->assertSee(__('ledger.account_type.liability'))
        ->assertSee(__('ledger.accounts.group'))
        ->assertDontSee(Money::chhetrum(700)->format());
});

it('archives and restores an account from the chart, after a confirm', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $advances = LedgerChart::account('1300');

    // Nothing happens until the dialog is confirmed; Cancel closes it.
    $screen = Livewire::test(AccountIndex::class)->call('confirm');
    expect(LedgerChart::account('1300')->archived_at)->toBeNull();
    $screen->call('askAbout', 'archive', $advances->id)->assertSet('asking', 'archive')->assertSee(__('ledger.accounts.archive_confirm', ['account' => '1300 Advances and deposits paid']))
        ->call('stopAsking')->assertSet('asking', '');
    expect(LedgerChart::account('1300')->archived_at)->toBeNull();

    $screen->call('askAbout', 'archive', $advances->id)->call('confirm')->assertSet('asking', '');
    $screen->assertHasNoErrors();
    expect(LedgerChart::account('1300')->archived_at)->not->toBeNull();
    // Shown struck through, with Restore.
    $screen->assertSeeHtml('line-through')->assertSee(__('ledger.accounts.restore'));

    $screen->call('askAbout', 'restore', $advances->id)->call('confirm')->assertHasNoErrors();
    expect(LedgerChart::account('1300')->archived_at)->toBeNull();

    // A mapped account is refused in words, above the chart.
    $screen->call('askAbout', 'archive', LedgerChart::account('1200')->id)->call('confirm')->assertSee(__('ledger.account.in_use'));
    $screen->assertHasErrors('formError');
    expect(LedgerChart::account('1200')->archived_at)->toBeNull();

    // Another school's account is no account here.
    $theirs = inSchool(twoSchools()[1], fn (): LedgerAccount => LedgerAccount::factory()->create());
    Livewire::test(AccountIndex::class)->call('askAbout', 'archive', $theirs->id)->assertNotFound();
    // And the dialog asks only its own questions.
    Livewire::test(AccountIndex::class)->call('askAbout', 'delete', $advances->id)->assertNotFound();
});

it('adds and edits an account on its form', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);

    Livewire::test(AccountForm::class)
        ->set('code', '5250')
        ->set('name', 'Garden')
        ->set('type', 'expense')
        ->set('parent', LedgerChart::account('5200')->id)
        ->set('isPostable', true)
        ->set('activity', 'operating')
        ->call('save')
        ->assertRedirect(route('ledger.accounts', ['school' => $a]));
    $garden = LedgerChart::account('5250');
    expect([$garden->name, $garden->parent_id, $garden->cash_flow_activity])->toBe(['Garden', LedgerChart::account('5200')->id, CashFlowActivity::Operating]);

    // A refusal shows under its field.
    Livewire::test(AccountForm::class)->set('code', '52')->set('name', 'Bad')->set('type', 'expense')->call('save')->assertHasErrors('code');
    Livewire::test(AccountForm::class)->set('code', '5260')->set('name', 'Bad')->set('type', 'not-a-type')->call('save')->assertHasErrors('type');
    Livewire::test(AccountForm::class)->set('code', '5260')->set('name', 'Bad')->set('type', 'expense')->set('parent', LedgerChart::account('4200')->id)->call('save')->assertHasErrors('parent');

    // Edited: the fields filled from the account.
    Livewire::test(AccountForm::class, ['account' => $garden])
        ->assertSet('code', '5250')->assertSet('type', 'expense')->assertSet('isPostable', true)
        ->set('name', 'Garden and grounds')
        ->call('save')
        ->assertHasNoErrors();
    expect(LedgerChart::account('5250')->name)->toBe('Garden and grounds');

    // An account with lines shows its type, group, code and postability as fixed; its name still changes.
    Postings::post(Postings::request([Postings::line('5250', Side::Debit, 100), Postings::line('1010', Side::Credit, 100)], '2026-11-10'));
    Livewire::test(AccountForm::class, ['account' => LedgerChart::account('5250')])
        ->assertSet('fixed', true)
        ->assertSee(__('ledger.accounts.fixed_hint'))
        ->set('type', 'income')
        ->call('save')
        ->assertHasErrors('type');
    Livewire::test(AccountForm::class, ['account' => LedgerChart::account('5250')])->set('name', 'Grounds')->call('save')->assertHasNoErrors();
    expect(LedgerChart::account('5250')->name)->toBe('Grounds')
        ->and(LedgerChart::account('5250')->type)->toBe(AccountType::Expense);

    // A money account is renamed only (NameMoneyAccount).
    Livewire::test(AccountForm::class, ['account' => LedgerChart::account('1010')])
        ->assertSet('money', true)
        ->set('name', 'Cash box')
        ->call('save')
        ->assertHasNoErrors();
    expect(LedgerChart::account('1010')->name)->toBe('Cash box')
        ->and(LedgerChart::account('1010')->money_kind)->toBe(MoneyKind::Cash);

    // A control or mapped account shows its type and postability fixed, by the rule SaveAccount refuses on.
    Livewire::test(AccountForm::class, ['account' => LedgerChart::account('1200')])
        ->assertSet('kindFixed', true)->assertSet('fixed', false)
        ->assertSee(__('ledger.accounts.kind_fixed_hint'));
    Livewire::test(AccountForm::class, ['account' => LedgerChart::account('1300')])->assertSet('kindFixed', false);

    // Another school's account is no account here: its edit page is a 404.
    $theirs = inSchool(twoSchools()[1], fn (): LedgerAccount => LedgerAccount::factory()->create());
    ActsInSchool::none();
    http()->actingAs($accountant)->get("/s/{$a->slug}/books/accounts/{$theirs->id}/edit")->assertNotFound();
    ActsInSchool::signedIn($a, $accountant);

    // The record id is the account the page was opened for; the browser cannot swap it.
    $other = LedgerChart::account('1400');
    expect(fn () => Livewire::test(AccountForm::class, ['account' => LedgerChart::account('5250')])->set('recordId', $other->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => Livewire::test(AccountForm::class, ['account' => LedgerChart::account('1300')])->set('money', true))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('adds a bank account from the chart', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    $screen = Livewire::test(AccountIndex::class)->call('askAbout', 'add_bank')->assertSet('asking', 'add_bank')->set('bankName', '  ')->call('confirm');
    $screen->assertHasErrors('bankName');
    $screen->set('bankName', 'Bhutan National Bank')->call('confirm')->assertSet('asking', '');
    $screen->assertHasNoErrors();

    $bank = LedgerAccount::query()->where('name', 'Bhutan National Bank')->sole();
    expect([$bank->code, $bank->money_kind, $bank->parent_id])->toBe(['1110', MoneyKind::Bank, LedgerChart::account('1000')->id]);
});

it('changes a mapping on the mappings screen', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    $screen = Livewire::test(Mappings::class);
    $screen->assertSeeInOrder([__('ledger.mapping_key.fees.receivable'), '1200 Fees receivable'])
        ->assertSee(__('ledger.mapping_key.banking.charges'));

    // Only accounts the key may use are offered.
    $screen->call('change', 'banking.charges')->assertSet('changing', 'banking.charges');
    $options = $screen->viewData('options');
    expect($options)->toHaveKey(LedgerChart::account('5490')->id)
        ->and($options)->not->toHaveKey(LedgerChart::account('4290')->id)
        ->and($options)->not->toHaveKey(LedgerChart::account('5400')->id);

    $screen->set('account', LedgerChart::account('4290')->id)->call('save');
    $screen->assertHasErrors('account');
    $screen->set('account', LedgerChart::account('5490')->id)->call('save')->assertSet('changing', '');
    $screen->assertHasNoErrors();
    expect(AccountMapping::query()->where('mapping_key', 'banking.charges')->sole()->account_id)->toBe(LedgerChart::account('5490')->id);

    // A key not in the template is not offered.
    $screen->call('change', 'payroll.net_pay_payable')->assertSet('changing', '');

    // Once its account has lines, the mapping shows as fixed, with no Change, and Change sent anyway opens nothing.
    Postings::post(Postings::request([Postings::line('fees.bad_debts', Side::Debit, 100), Postings::line('1010', Side::Credit, 100)], '2026-11-10'));
    Livewire::test(Mappings::class)->call('change', 'fees.bad_debts')->assertSet('changing', '')->assertDontSee(__('ledger.mappings.change_row', ['key' => __('ledger.mapping_key.fees.bad_debts')]));
    // Nor is another account a module finds by its system key offered: opening balances never list 3100.
    $opening = Livewire::test(Mappings::class)->call('change', 'ledger.opening_equity');
    expect($opening->viewData('options'))->toHaveKey(LedgerChart::account('3900')->id)
        ->and($opening->viewData('options'))->not->toHaveKey(LedgerChart::account('3100')->id);
    Livewire::test(Mappings::class)->assertSeeInOrder([__('ledger.mapping_key.fees.bad_debts'), '5500 Bad debts written off', __('ledger.mappings.fixed'), __('ledger.mapping_key.ledger.opening_equity')]);
});

it('shows Chart of accounts in the navigation once the ledger is on', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    $routes = fn (): array => inSchool($a, fn (): array => array_map(
        fn (NavItem $item): string => $item->route,
        app(Navigation::class)->for(app(SchoolAccess::class)->resolve($accountant, $a)),
    ));

    expect($routes())->not->toContain('ledger.accounts');
    feesBooksOf($a);
    ActsInSchool::none();
    expect($routes())->toContain('ledger.accounts');
});
