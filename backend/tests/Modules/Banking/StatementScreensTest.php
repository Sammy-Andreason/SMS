<?php

declare(strict_types=1);

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Livewire\Accounts\Form;
use App\Modules\Banking\Livewire\Accounts\Format;
use App\Modules\Banking\Livewire\Statements\Import;
use App\Modules\Banking\Livewire\Statements\Index;
use App\Modules\Banking\Livewire\Statements\Show;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\StatementImportStatus;
use App\Platform\Authorization\Role;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankStatements;

/*
 * The statement screens (design 7.2 "Bank accounts", "Import statement"; plan F2): a bank's statement format with a
 * try on a file, the import (upload, preview with the balance check and "n new, m already imported", Import), the
 * statements list and one statement. The accountant's alone: nobody else opens them (Review Focus 10).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('opens the statement screens to the accountant only', function (): void {
    [$a, $b] = twoSchools();
    [, $accountant] = Banking::books($a);
    BankStatements::format();
    $statement = BankStatements::import(BankStatements::fixture('plain.csv'));
    $bank = BankStatements::bank();
    ActsInSchool::none();

    $paths = ["banking/accounts/{$bank->id}/format", 'banking/statements', 'banking/statements/import', "banking/statements/{$statement->id}"];
    foreach ($paths as $path) {
        http()->actingAs($accountant)->get("/s/{$a->slug}/{$path}")->assertOk();
    }
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        foreach ($paths as $path) {
            http()->actingAs($user)->get("/s/{$a->slug}/{$path}")->assertForbidden();
        }
    }

    // Another school's accountant does not find this school's statement.
    [, $other] = Banking::books($b);
    ActsInSchool::none();
    http()->actingAs($other)->get("/s/{$b->slug}/banking/statements/{$statement->id}")->assertNotFound();
});

it('saves a statement format from the bank details, and tries it on a file without storing it', function (): void {
    [$a] = Banking::books();
    $bank = BankStatements::bank();

    Livewire::test(Form::class, ['account' => $bank])
        ->assertSee(__('banking.format.missing_hint'))
        ->assertSee(route('banking.accounts.format', ['school' => $a, 'account' => $bank->id]));

    // Each date format's example names its day as the app writes days (live test M13).
    Livewire::test(Format::class, ['account' => $bank])->assertSee('Like 2026-01-31 (for 31 Jan 2026)');

    $form = Livewire::test(Format::class, ['account' => $bank])
        ->set('map.header_row', '3')->set('map.date', 'Txn Date')->set('map.date_format', 'd/m/Y')->set('map.description', 'Description')
        ->set('map.reference', 'Reference')->set('map.money_in', 'Deposit')->set('map.money_out', 'Withdrawal')->set('map.balance', 'Balance')
        ->set('map.opening_row', '1')->set('map.opening_col', 'b')->set('map.closing_row', '2')->set('map.closing_col', 'B')
        ->set('file', BankStatements::fixture('plain.csv'))
        ->call('tryFile')
        ->assertSee('The file reads: 4 lines.')
        ->assertSee('-REVERSAL of charge')
        ->assertSee('Nu. 10,000.00, in credit');
    expect(StoredFile::query()->count())->toBe(0)
        ->and(BankAccount::query()->findOrFail($bank->id)->parser_options)->toBe([]);

    // A try that cannot read the file says why, in words.
    $form->set('map.date', 'Value Date')->set('file', BankStatements::fixture('plain.csv'))->call('tryFile')
        ->assertSee('Row 3: The column Value Date is not in this row. Check the statement format.');

    $form->set('map.date', 'Txn Date')->call('save')->assertRedirect();
    $form->assertHasNoErrors();
    expect(BankAccount::query()->findOrFail($bank->id)->parser_options)->toEqual([...BankStatements::FORMAT, 'opening' => ['row' => 1, 'col' => 'B'], 'cr_dr' => false, 'delimiter' => ',']);

    // A field refused shows under its own field.
    $bank = BankStatements::bank();
    Livewire::test(Format::class, ['account' => $bank])->set('map.money_out', '')->call('save')->assertHasErrors('map.money_out');
    Livewire::test(Format::class, ['account' => $bank])->set('map.closing_row', '')->set('map.closing_col', '')->call('save')->assertHasErrors('map.closing_row');
});

it('checks a statement, shows the preview, and imports it', function (): void {
    [$a] = Banking::books();
    BankStatements::format();
    BankStatements::import(BankStatements::fixture('plain.csv'));
    $bank = BankStatements::bank();

    $page = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->assertDontSee(__('banking.statement.opening_sign'))
        ->set('file', BankStatements::fixture('overlap.csv'))
        ->call('check')
        ->assertSet('checked', true)
        ->assertSee('2 new lines, 2 already imported.')
        ->assertSee(__('banking.statement.agrees'))
        ->assertSee('Supplier payment');

    $page->call('importStatement');
    $page->assertHasNoErrors();
    $statement = BankStatement::query()->latest('imported_at')->orderByDesc('id')->firstOrFail();
    $page->assertRedirect(route('banking.statements.show', ['school' => $a, 'statement' => $statement->id]));
    expect($statement->new_line_count)->toBe(2);

    // The same file again: the check finds nothing new and offers no Import (live test M13); sent anyway, refused on
    // the file field.
    $again = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->set('file', BankStatements::fixture('overlap.csv'))->call('check')
        ->assertSee(__('banking.statement.nothing_new'))->assertDontSeeHtml('wire:click="importStatement"');
    $again->call('importStatement')->assertHasErrors('file');
});

it('says when the balances do not add up, offers no Import, and asks for typed balances when the format has no cells', function (): void {
    Banking::books();
    BankStatements::format();
    $bank = BankStatements::bank();

    Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->set('file', BankStatements::fixture('bad-balance.csv'))->call('check')
        ->assertSee(__('banking.statement.balance_mismatch'))
        ->assertDontSeeHtml('wire:click="importStatement"');

    BankStatements::format(BankStatements::plainFormat());
    $csv = BankStatements::upload(BankStatements::csv([['02/11/2026', 'Fee deposit', 'FT-1', '', '1,000.00']]));
    $page = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->assertSee(__('banking.statement.opening_sign'))
        ->set('file', $csv)->call('check');
    $page->assertHasErrors('openingAmount');
    $page->set('openingAmount', '500')->set('openingSign', BalanceSign::Overdrawn->value)->set('closingAmount', '500')
        ->call('check')->assertSee('Nu. 500.00, overdrawn')
        ->call('importStatement');
    $page->assertHasNoErrors();
    expect(BankStatement::query()->sole()->opening_sign)->toBe(BalanceSign::Overdrawn);
});

it('a large statement goes to the background, and its refusal shows on the list for the person who imported it', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $bank = BankStatements::bank();
    Queue::fake();
    $lines = array_fill(0, 501, ['02/11/2026', 'Fee deposit', '', '', '1.00']);

    $page = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->set('file', BankStatements::upload(BankStatements::csv($lines)))
        ->set('openingAmount', '0')->set('closingAmount', '501')
        ->call('check')->call('importStatement');
    $page->assertHasNoErrors();
    $page->assertRedirect();
    $import = BankStatementImport::query()->sole();

    Livewire::test(Index::class)->assertSee('is being imported')->assertSeeHtml('wire:poll');

    $import->fail([4 => ['The date in column A is empty.']]);
    Livewire::test(Index::class)->assertSee('was not imported')->assertSee('Row 4: The date in column A is empty.')->assertDontSeeHtml('wire:poll');
});

it('lists statements, shows one with its lines and opens its file', function (): void {
    [$a] = Banking::books();
    BankStatements::format();
    $statement = BankStatements::import(BankStatements::fixture('plain.csv'));
    assert($statement instanceof BankStatement);

    Livewire::test(Index::class)
        ->assertSee('3 Nov 2026 to 12 Nov 2026')
        ->assertSee('4 of 4')
        ->assertSee(route('banking.statements.show', ['school' => $a, 'statement' => $statement->id]));

    $show = Livewire::test(Show::class, ['statement' => $statement])
        ->assertSee('4 new lines, 0 already imported.')
        ->assertSee('Cheque paid')
        ->assertSee('Nu. 11,200.00, in credit');
    $show->call('openStatementFile')->assertRedirectContains('/files/'.$statement->file_id);
});

it('pages a statement\'s lines a hundred at a time', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $lines = [];
    for ($i = 1; $i <= 101; $i++) {
        $lines[] = ['02/11/2026', 'Line '.$i, '', '', '1.00'];
    }
    $statement = BankStatements::import(BankStatements::upload(BankStatements::csv($lines)), BankStatements::balances(0, 101));
    assert($statement instanceof BankStatement);
    expect(BankStatementLine::query()->count())->toBe(101);

    Livewire::test(Show::class, ['statement' => $statement])->assertSee('Line 100')->assertDontSee('Line 101')
        ->call('nextPage')->assertSee('Line 101')->assertDontSee('Line 99');
});

it('refuses a tampered locked id on the statement screens', function (): void {
    Banking::books();
    BankStatements::format();
    $statement = BankStatements::import(BankStatements::fixture('plain.csv'));
    $bank = BankStatements::bank();

    expect(fn () => Livewire::test(Show::class, ['statement' => $statement])->set('statementId', (string) Str::uuid7()))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => Livewire::test(Format::class, ['account' => $bank])->set('recordId', (string) Str::uuid7()))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => Livewire::test(Format::class, ['account' => $bank])->set('trying', true))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => Livewire::test(Import::class)->set('checked', true))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('refuses another account id on the import form', function (): void {
    Banking::books();
    BankStatements::format();

    Livewire::withQueryParams(['account' => (string) Str::uuid7()])->test(Import::class)
        ->set('file', BankStatements::fixture('plain.csv'))->call('check')->assertHasErrors('account');
    expect(BankStatement::query()->count())->toBe(0);
});

it('opens a stored CSV and Excel statement through the signed link, as an attachment', function (): void {
    [$a, $accountant] = Banking::books();
    BankStatements::format();
    $csv = BankStatements::import(BankStatements::fixture('plain.csv'));
    $xlsx = BankStatements::import(BankStatements::fixture('plain.xlsx'));
    assert($csv instanceof BankStatement && $xlsx instanceof BankStatement);
    $links = [];
    foreach ([$csv, $xlsx] as $statement) {
        $redirect = Livewire::test(Show::class, ['statement' => $statement])->call('openStatementFile');
        $links[] = app(FileStore::class)->temporaryUrl($statement->file()->firstOrFail());
        $redirect->assertRedirectContains('/files/'.$statement->file_id);
    }
    ActsInSchool::none();

    $first = http()->actingAs($accountant)->get($links[0]);
    $first->assertOk();
    expect($first->headers->get('Content-Type'))->toStartWith('text/')
        ->and($first->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($first->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($first->streamedContent())->toBe(file_get_contents(base_path('tests/Fixtures/statements/plain.csv')));
    $second = http()->actingAs($accountant)->get($links[1]);
    $second->assertOk();
    expect($second->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($second->streamedContent())->toBe(file_get_contents(base_path('tests/Fixtures/statements/plain.xlsx')));
});

it('marks each previewed line new or already imported, and asks for the tick before importing new lines inside an imported period (review I2)', function (): void {
    Banking::books();
    BankStatements::format(['reference' => '']);
    BankStatements::import(BankStatements::fixture('plain.csv'));
    BankStatements::format();
    $bank = BankStatements::bank();

    $page = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->set('file', BankStatements::fixture('overlap.csv'))->call('check')
        ->assertSee(__('banking.statement.line_known'))
        ->assertSee(__('banking.statement.line_new'))
        ->assertSee(trans_choice('banking.statement.overlap_warning', 1, ['count' => 1]))
        ->call('importStatement');
    $page->assertHasErrors('overlapConfirmed');
    expect(BankStatement::query()->count())->toBe(1);

    $page->set('overlapConfirmed', true)->call('check')->call('importStatement');
    $page->assertHasNoErrors();
    expect(BankStatement::query()->count())->toBe(2);
});

it('warns on the format screen, once the account has statements, that a change can make old lines look new', function (): void {
    Banking::books();
    BankStatements::format();
    $bank = BankStatements::bank();
    Livewire::test(Format::class, ['account' => $bank])->assertDontSee(__('banking.format.has_statements'));

    BankStatements::import(BankStatements::fixture('plain.csv'));
    Livewire::test(Format::class, ['account' => BankStatements::bank()])->assertSee(__('banking.format.has_statements'));
});

it('dismisses a refused background import from the list', function (): void {
    [, $accountant] = Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $failed = BankStatementImport::factory()->create(['uploaded_by_user_id' => $accountant->id, 'status' => StatementImportStatus::Failed, 'errors' => [0 => ['Refused here.']], 'bank_account_id' => BankStatements::bank()->id]);

    Livewire::test(Index::class)->assertSee('Refused here.')
        ->call('dismiss', $failed->id)
        ->assertDontSee('Refused here.');
    expect($failed->refresh()->dismissed_at)->not->toBeNull();
});

it('imports only what was checked, and forgets the tick when the file changes (F2 fix round 2)', function (): void {
    Banking::books();
    BankStatements::format(['reference' => '']);
    BankStatements::import(BankStatements::fixture('plain.csv'));
    BankStatements::format();
    $bank = BankStatements::bank();

    // Import with no Check first: refused on the page.
    $page = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->set('file', BankStatements::fixture('overlap.csv'))->call('importStatement');
    $page->assertHasErrors(['file' => __('banking.statement.check_first')]);
    expect(BankStatement::query()->count())->toBe(1);

    // Ticked, then another file chosen: the tick goes with the old file.
    $page->call('check')->set('overlapConfirmed', true)->set('file', BankStatements::fixture('overlap.csv'))
        ->assertSet('overlapConfirmed', false)
        ->assertSet('checked', false);
});

it('clears the tick and shows the new count when more lines came to overlap after the check (F2 fix round 3, m5)', function (): void {
    Banking::books();
    BankStatements::format(['reference' => '']);
    BankStatements::import(BankStatements::fixture('plain.csv'));
    BankStatements::format();
    $bank = BankStatements::bank();

    $page = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->set('file', BankStatements::fixture('overlap.csv'))->call('check')
        ->assertSet('checkedOverlap', 1)->set('overlapConfirmed', true);
    // Meanwhile a statement covering 15 and 18 November comes in: the two new lines of overlap.csv now overlap too.
    BankStatements::format(BankStatements::plainFormat());
    BankStatements::import(BankStatements::upload(BankStatements::csv([['14/11/2026', 'Service charge', '', '5.00', ''], ['19/11/2026', 'Service charge', '', '5.00', '']])), BankStatements::balances(100, 90));
    BankStatements::format();

    $page->call('importStatement')
        ->assertSet('overlapConfirmed', false)
        ->assertSet('checkedOverlap', 3)
        ->assertSee(__('banking.statement.overlap_changed', ['count' => '3']));
    $page->assertHasErrors('overlapConfirmed');
    expect(BankStatement::query()->count())->toBe(2);
});

it('fills the period from the lines on Check, keeps an end moved to the month end, and empties it for a new file (review I-1)', function (): void {
    Banking::books();
    BankStatements::format();
    $bank = BankStatements::bank();

    // plain.csv runs from 3 to 12 Nov; the clock reads 28 Nov.
    $page = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->set('file', BankStatements::fixture('plain.csv'))
        ->call('check')
        ->assertSet('periodFrom', '2026-11-03')
        ->assertSet('periodTo', '2026-11-12');

    // An end before the last line is refused on its field; one after today too.
    $page->set('periodTo', '2026-11-11')->call('check')->assertHasErrors(['periodTo' => __('banking.statement.period_to_before_last_line', ['day' => '12 Nov 2026'])]);
    $page->set('periodTo', '2026-11-29')->call('check')->assertHasErrors(['periodTo' => __('banking.statement.period_to_future')]);

    $page->set('periodTo', '2026-11-28')->call('check')->assertSet('checked', true)->assertSet('periodTo', '2026-11-28')
        ->call('importStatement')->assertHasNoErrors();
    expect(BankStatement::query()->sole()->period_to->toDateString())->toBe('2026-11-28');

    // Another file: its period is read from its own lines again.
    $page->set('periodTo', '2026-11-28')->set('file', BankStatements::fixture('plain.xlsx'))->assertSet('periodTo', '')->assertSet('periodFrom', '');
});

it('refuses a period end that is not a date on its field, rather than reading the lines\' own date (re-review minor 8)', function (): void {
    Banking::books();
    BankStatements::format();
    $bank = BankStatements::bank();

    $page = Livewire::withQueryParams(['account' => $bank->id])->test(Import::class)
        ->set('file', BankStatements::fixture('plain.csv'))
        ->set('periodFrom', '2026-11-31')->set('periodTo', 'end of Nov');
    $page->call('check')->assertSet('checked', false)->assertSet('periodTo', 'end of Nov')
        ->assertHasErrors(['periodFrom' => __('banking.statement.period_from_invalid')]);
    $page->set('periodFrom', '2026-11-03');
    $page->call('check')->assertSet('checked', false)->assertSet('periodTo', 'end of Nov')
        ->assertHasErrors(['periodTo' => __('banking.statement.period_to_invalid')]);

    // Put right, it checks; the empty start takes the first line's date.
    $page->set('periodFrom', '')->set('periodTo', '2026-11-28');
    $page->call('check')->assertSet('checked', true)->assertSet('periodFrom', '2026-11-03')->assertHasNoErrors();
});

it('shows on the preview when the opening balance does not follow from the statements already imported (review minor 3)', function (): void {
    Banking::books();
    BankStatements::format();
    BankStatements::import(BankStatements::fixture('plain.csv'));

    // plain.csv closes at 11,200 on 12 Nov; plain.xlsx opens at 11,200 on 20 Nov: it follows.
    Livewire::withQueryParams(['account' => BankStatements::bank()->id])->test(Import::class)
        ->set('file', BankStatements::fixture('plain.xlsx'))->call('check')
        ->assertSet('checked', true)
        ->assertDontSee('is not what the statements already imported give');

    BankStatements::format(BankStatements::plainFormat());
    Livewire::withQueryParams(['account' => BankStatements::bank()->id])->test(Import::class)
        ->set('file', BankStatements::upload(BankStatements::csv([['20/11/2026', 'Fee deposit', 'FT-9', '', '100.00']])))
        ->set('openingAmount', '11000.00')->set('closingAmount', '11100.00')->call('check')
        ->assertSee(__('banking.statement.opening_differs', ['opening' => BalanceSign::Credit->shown(Money::ngultrum(11_000)), 'expected' => BalanceSign::Credit->shown(Money::ngultrum(11_200))]));
});
