<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\SaveClaimAccounts;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Livewire\Claims\Index;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Support\ClaimAccounts;
use App\Modules\Fees\Support\ClaimsHomeCard;
use App\Modules\Fees\Support\ReceiptLinks;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeClaims;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\Periods;

/*
 * The payment proof queue (F6): accounts see each parent's claim with the child, what the child owes now, the
 * screenshot and the duplicate finding, and confirm it (through ConfirmPaymentClaim, which posts as the web form
 * does) or reject it with a reason. The receipt is stored once the confirm has committed.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    // The receipt renders after the confirm; a test of the screen does not need its retry run.
    Queue::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    app()->forgetInstance(AccessContext::class);
    ActsInSchool::none();
});

/**
 * FeePayments::school() (the accountant signed in) with Pema and Dawa in V-A, each owing Nu. 14,000 March tuition.
 *
 * @return array{school: School, accountant: User, section: Section, pema: Student, dawa: Student}
 */
function csqSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'section' => $section, 'pema' => $pema] = FeePayments::school();
    $dawa = FeeEnrolments::enrol($section, 'Dawa');
    FeeDues::generate($dawa, '2026-03-01');

    return [
        'school' => $school, 'accountant' => $accountant, 'section' => $section,
        'pema' => Student::query()->findOrFail($pema->student_id),
        'dawa' => Student::query()->findOrFail($dawa->student_id),
    ];
}

/**
 * A waiting claim for $student: Nu. 14,000 by mBoB, paid on 14 November 2026, sent by a guardian named $sender.
 *
 * @param  array<string, mixed>  $attributes
 */
function csqClaim(Student $student, string $sender = 'Deki Dorji', array $attributes = []): FeePaymentClaim
{
    return FeePaymentClaim::factory()->create($attributes + [
        'student_id' => $student->id,
        'sent_by_guardian_id' => Guardian::factory()->create(['name' => $sender])->id,
    ]);
}

/** Signs $user in with exactly $granted, as a custom role would give them. */
/** @param  list<string>  $granted */
function csqAs(User $user, array $granted): void
{
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [], null, [], null, app(PermissionRegistry::class), $granted));
}

it('pins the Actions header with its Check cells, and keeps the columns from being squeezed under them (N2)', function (): void {
    ['pema' => $pema] = csqSchool();
    csqClaim($pema, 'Deki Dorji');

    $html = Livewire::test(Index::class)->html();
    expect(substr_count($html, 'class="ui-pin-end'))->toBe(2)
        ->and($html)->toContain('<table class="ui-table ui-table-pin-end">')
        ->and($html)->toMatch('/<th scope="col" class="ui-pin-end">\s*<span class="sr-only">'.preg_quote(__('fees.claims.col.actions'), '/').'/');
    $css = (string) file_get_contents(resource_path('css/app.css'));
    expect($css)->toContain('.ui-table .ui-pin-end')->toContain('min-width: max-content');
});

it('lists waiting claims oldest first with the screenshot link and what the child owes', function (): void {
    ['pema' => $pema, 'dawa' => $dawa, 'section' => $section] = csqSchool();
    $later = csqClaim($dawa, 'Karma Wangmo', ['sent_at' => '2026-11-14 09:00:00', 'amount' => Money::ngultrum(9_000), 'journal_number' => '5555 6666', 'journal_key' => '55556666', 'method' => PaymentMethod::Mpay]);
    $first = csqClaim($pema, 'Deki Dorji', ['sent_at' => '2026-11-13 09:00:00', 'note' => 'For March', 'journal_number' => '7729 0415', 'journal_key' => '77290415']);
    // Checked claims are on their own tabs.
    FeePaymentClaim::factory()->rejected('Not on the statement')->create(['student_id' => $pema->id]);
    // Pema owes April too: what she owes now differs from what was paid.
    FeeDues::generate(Enrolment::query()->where('student_id', $pema->id)->sole(), '2026-04-01');

    $screen = Livewire::test(Index::class);
    $screen->assertSet('tab', 'waiting')
        ->assertSeeInOrder([$pema->fullName(), $dawa->fullName()])
        ->assertSee($section->label())
        ->assertSee($pema->admission_no)
        // What each child owes now (Pema March and April), and what the claim says was paid.
        ->assertSee('Nu. 28,000.00')
        ->assertSee('Nu. 14,000.00')
        ->assertSee('Nu. 9,000.00')
        ->assertSee('7729 0415')
        ->assertSee(__('fees.payment.method.mpay'))
        ->assertSee('14 Nov 2026')
        ->assertSee('Deki Dorji')
        ->assertSee('Karma Wangmo')
        ->assertSee('For March')
        ->assertDontSee('Not on the statement');

    // The screenshot opens by a link signed when it is clicked (F6-m1), shown in the browser: none sits in the page to
    // expire while the queue is left open.
    expect($screen->html())->not->toContain('signature=');
    foreach ([$first, $later] as $claim) {
        $screen->call('openScreenshot', $claim->id)->assertDispatched('ui-open-tab', function (string $name, array $params) use ($claim): bool {
            $url = is_string($params['url'] ?? null) ? $params['url'] : '';

            return str_contains($url, $claim->screenshot_file_id) && str_contains($url, 'inline=1') && str_contains($url, 'signature=');
        });
    }
});

it('signs the screenshot link when it is opened, so a queue left open still opens it', function (): void {
    ['pema' => $pema] = csqSchool();
    $claim = csqClaim($pema);
    $rejected = FeePaymentClaim::factory()->rejected()->create(['student_id' => $pema->id]);
    $screen = Livewire::test(Index::class);

    // Ten minutes later, twice the link's life: the link is signed now and opens for five more minutes.
    Carbon::setTestNow(now()->addMinutes(10));
    $screen->call('openScreenshot', $claim->id)->assertDispatched('ui-open-tab', function (string $name, array $params) use ($claim): bool {
        $url = is_string($params['url'] ?? null) ? $params['url'] : '';
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return str_contains($url, $claim->screenshot_file_id) && (int) ($query['expires'] ?? 0) > now()->getTimestamp();
    });

    // A checked claim's screenshot opens from its own tab; a claim that is not there, or is another school's, is not
    // found.
    $screen->set('tab', 'rejected')->call('openScreenshot', $rejected->id)->assertDispatched('ui-open-tab');
    $screen->call('openScreenshot', 'nope')->assertNotFound();
    $theirs = inSchool(FeeClaims::takenInAnotherSchool('77290415'), fn (): string => FeePaymentClaim::query()->sole()->id);
    Livewire::test(Index::class)->call('openScreenshot', $theirs)->assertNotFound();
});

it('refuses open and the screenshot link to someone whose fees.claim.verify went after the page was drawn', function (): void {
    // Review minor 6: each asks in the method itself, as confirm, reject and saveAccounts do, so moving boot()'s check
    // to mount() would still refuse them.
    ['pema' => $pema] = csqSchool();
    $claim = csqClaim($pema);
    $clerk = User::factory()->create();
    foreach (['open', 'openScreenshot'] as $method) {
        csqAs($clerk, ['fees.claim.verify']);
        $screen = Livewire::test(Index::class)->assertOk();
        csqAs($clerk, []);
        $screen->call($method, $claim->id)->assertForbidden();
    }
});

it('confirms a claim into the default account and shows the receipt', function (): void {
    ['pema' => $pema] = csqSchool();
    SchoolSetting::query()->create(['key' => 'fees.claims.mbob_account', 'value' => FeePayments::account('1100')]);
    $claim = csqClaim($pema);

    $screen = Livewire::test(Index::class);
    $screen->call('open', $claim->id)->assertSet('account', FeePayments::account('1100'))->assertSeeHtml('wire:click="askConfirm"')
        // The panel names what is checked, not only the child (browser test M17): the amount and method, the journal
        // number, the paid date, who sent it, and the screenshot.
        ->assertSeeHtmlInOrder(['id="claim-panel-title"', 'Nu. 14,000.00', e(__('fees.payment.method.mbob')), e($claim->journal_number), '14 Nov 2026', 'Deki Dorji', e(__('fees.claims.view_screenshot')), 'wire:model.live="account"']);
    // No account chosen: refused under the select, before any confirm is asked.
    $screen->set('account', '')->call('askConfirm')->assertSet('asking', '')->assertHasErrors('account');
    expect(FeePayment::query()->count())->toBe(0);

    // Confirm asks first (browser test M18), naming the amount, the child and the account; Cancel posts nothing, and a
    // confirm sent with no question open does nothing.
    $account = FeePayments::account('1100');
    $accountName = LedgerAccount::query()->findOrFail($account)->name;
    $screen->set('account', $account)->call('askConfirm')->assertSet('asking', 'confirm')
        ->assertSee(__('fees.claims.confirm_ask', ['amount' => 'Nu. 14,000.00', 'child' => $pema->fullName(), 'account' => $accountName]))
        ->assertSee(__('fees.claims.confirm_warning'))
        ->call('stopAsking')->assertSet('asking', '')->assertSet('openId', $claim->id)
        ->call('confirm');
    expect(FeePayment::query()->count())->toBe(0);
    $screen->call('askConfirm')->call('confirm')->assertHasNoErrors();
    $screen->assertSee('Confirmed. Receipt RCT-2026-000001.')->assertSet('asking', '');

    $payment = FeePayment::query()->sole();
    expect($claim->fresh()?->status)->toBe(ClaimStatus::Confirmed)
        ->and($claim->fresh()?->fee_payment_id)->toBe($payment->id)
        ->and($payment->deposit_account_id)->toBe(FeePayments::account('1100'))
        ->and($payment->receipt_file_id)->not->toBeNull();
    $screen->assertSeeHtml(e(ReceiptLinks::print($payment)))->assertSee(__('fees.claims.print_receipt'))
        // Gone from the waiting tab; on the confirmed tab with its receipt.
        ->assertSet('openId', null)
        ->assertDontSee($pema->fullName());
    // Its Print receipt goes once another claim is checked or the tab changes.
    $screen->set('tab', 'rejected')->assertDontSee(__('fees.claims.print_receipt'))
        ->set('tab', 'confirmed')
        ->assertSee($pema->fullName())
        ->assertSee('RCT-2026-000001')
        ->assertSeeHtml(e(ReceiptLinks::page($payment)));
});

it('stores the receipt only once the confirm has committed', function (): void {
    ['pema' => $pema] = csqSchool();
    $claim = csqClaim($pema);
    $screen = Livewire::test(Index::class);
    $screen->call('open', $claim->id)->set('account', FeePayments::account('1100'));

    /** @var list<array{string, int}> $log */
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log): void {
        $log[] = [$query->sql, DB::transactionLevel()];
    });
    $screen->call('askConfirm')->call('confirm')->assertHasNoErrors();

    $claimUpdate = array_key_first(array_filter($log, fn (array $row): bool => str_starts_with($row[0], 'update "fee_payment_claims"')));
    $fileInsert = array_key_first(array_filter($log, fn (array $row): bool => str_starts_with($row[0], 'insert into "files"')));

    // The file is written after the claim is confirmed, and not nested inside the confirm's transaction.
    if (! is_int($claimUpdate) || ! is_int($fileInsert)) {
        throw new LogicException('The confirm wrote no claim update or no receipt file.');
    }
    expect($fileInsert)->toBeGreaterThan($claimUpdate)
        ->and($log[$fileInsert][1])->toBeLessThanOrEqual($log[$claimUpdate][1])
        ->and(FeePayment::query()->sole()->receipt_file_id)->not->toBeNull();
});

it('confirms into another account the clerk picks', function (): void {
    ['pema' => $pema] = csqSchool();
    SchoolSetting::query()->create(['key' => 'fees.claims.mbob_account', 'value' => FeePayments::account('1100')]);
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $claim = csqClaim($pema);

    Livewire::test(Index::class)
        ->call('open', $claim->id)
        // Only the accounts RecordPayment takes for mBoB: the banks, not cash on hand.
        ->assertSee('Bhutan National Bank')
        ->set('account', $other->id)
        ->call('askConfirm')->call('confirm')
        ->assertHasNoErrors();

    expect(FeePayment::query()->sole()->deposit_account_id)->toBe($other->id);
});

it('offers post on today\'s date only after a closed-month refusal, then confirms', function (): void {
    // Review Focus 3.
    ['pema' => $pema, 'dawa' => $dawa] = csqSchool();
    $claim = csqClaim($pema, attributes: ['paid_on' => '2026-10-20']);
    $other = csqClaim($dawa, 'Karma Wangmo');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-10-01')->sole());
    $files = StoredFile::query()->count();

    $screen = Livewire::test(Index::class);
    $screen->call('open', $claim->id)
        ->set('account', FeePayments::account('1100'))
        ->assertSet('offerPostOnToday', false)
        ->assertDontSee(__('fees.payments.record.post_on_today'))
        ->call('askConfirm')->call('confirm')
        ->assertHasErrors('formError');
    $screen->assertSee(__(RecordPayment::PERIOD_CLOSED))
        ->assertSet('offerPostOnToday', true)
        ->assertSee(__('fees.payments.record.post_on_today'));

    // Nothing posted, no receipt stored, and the claim still waits.
    expect(FeePayment::query()->count())->toBe(0)
        ->and(StoredFile::query()->count())->toBe($files)
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting);

    // The offer is that claim's: opening another one takes it away.
    $screen->set('postOnToday', true)->call('open', $other->id)
        ->assertSet('offerPostOnToday', false)->assertSet('postOnToday', false)
        ->call('open', $claim->id)->set('account', FeePayments::account('1100'))
        ->call('askConfirm')->call('confirm')->assertSet('offerPostOnToday', true)
        ->set('postOnToday', true)
        ->call('askConfirm')->call('confirm')
        ->assertHasNoErrors();
    $screen->assertSee('Confirmed. Receipt RCT-2026-000001.');

    $payment = FeePayment::query()->sole();
    expect([$payment->received_on->toDateString(), $payment->entry_date->toDateString()])->toBe(['2026-10-20', '2026-11-15'])
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Confirmed)
        ->and($other->fresh()?->status)->toBe(ClaimStatus::Waiting);
});

it('shows the duplicate finding for the account chosen', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = csqSchool();
    $web = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: '7729 0415');
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $claim = csqClaim($dawa, attributes: ['journal_number' => '77290415', 'journal_key' => '77290415']);

    // Into the same bank: the refusal RecordPayment would give, naming the receipt.
    $screen = Livewire::test(Index::class);
    $screen->call('open', $claim->id)
        ->set('account', FeePayments::account('1100'))
        ->assertSee($web->receipt_no)
        ->assertSee(__('fees.claims.duplicate_refused'))
        // The opened claim is the waiting proof with this number: the payment form's queue warning is not for it.
        ->assertDontSee(__('fees.payment.reference_warning.claim_waiting'));

    // Into another account: the school-wide rule (ClaimJournal, P81, P82). The screen offers no Confirm then, and a
    // confirm asked for anyway is not put to the clerk (pilot browser test, Major 2); nothing is recorded.
    $screen->set('account', $other->id)
        ->assertSee(__('fees.claim.journal_used_elsewhere', ['receipt' => $web->receipt_no, 'date' => '10 Nov 2026']))
        ->assertDontSeeHtml('wire:click="askConfirm"')
        ->call('askConfirm')->assertSet('asking', '');
    expect(FeePayment::query()->count())->toBe(1);
    $screen->assertSee(__('fees.claim.journal_used_elsewhere', ['receipt' => $web->receipt_no, 'date' => '10 Nov 2026']));

    expect(FeePayment::query()->count())->toBe(1)
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting);

    // A claim with a number of its own shows no finding.
    $fresh = csqClaim($pema, 'Karma Wangmo', ['journal_number' => '31313131', 'journal_key' => '31313131']);
    $screen->call('open', $fresh->id)->set('account', FeePayments::account('1100'))
        ->assertDontSee(__('fees.claims.duplicate_refused'))
        ->assertDontSee($web->receipt_no);
});

it('shows a security deposit\'s number as refused once, saying to reject the claim and use the payment form, and never offers Confirm over it (merge with the M18 dialog; pilot browser test, Major 2)', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = csqSchool();
    $deposit = app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-11-10'),
        PaymentMethod::BankTransfer, FeePayments::account(), '7729 0415'));
    $claim = csqClaim($dawa, attributes: ['journal_number' => '77290415', 'journal_key' => '77290415']);
    $refused = __('fees.claim.journal_on_deposit', ['receipt' => $deposit->receipt_no, 'date' => '10 Nov 2026']);
    expect((string) $refused)->toContain('Reject this claim', 'payment form')
        ->and(str_contains((string) $refused, 'tick "The same transfer" below'))->toBeFalse();

    $screen = Livewire::test(Index::class);
    $screen->call('open', $claim->id)
        ->set('account', FeePayments::account('1100'))
        ->assertSee($refused)
        // One message: not the payment form's deposit warning, whose tick the claim has no place for.
        ->assertDontSee('tick "The same transfer" below')
        ->assertDontSeeHtml('wire:click="askConfirm"');
    expect(substr_count((string) $screen->html(), e($refused)))->toBe(1);

    // Confirm sent anyway: no dialog, the same one message, and "Paid into" kept.
    $screen->call('askConfirm')->assertSet('asking', '')->assertSet('account', FeePayments::account('1100'));
    expect(substr_count((string) $screen->html(), e($refused)))->toBe(1);
    $screen->call('confirm')->assertSet('asking', '')->assertSet('account', FeePayments::account('1100'));

    expect(FeePayment::query()->count())->toBe(0)
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting);
});

it('refuses on the screen a confirm asked before the number reached a deposit or a receipt, through the Action, and records nothing (browser fix review m1)', function (string $lands): void {
    ['pema' => $pema, 'dawa' => $dawa] = csqSchool();
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $claim = csqClaim($dawa, attributes: ['journal_number' => '77290415', 'journal_key' => '77290415']);

    // Asked while the number is clean: the dialog opens.
    $screen = Livewire::test(Index::class);
    $screen->call('open', $claim->id)->set('account', $other->id)->call('askConfirm')->assertSet('asking', 'confirm');

    // Meanwhile the number lands on a deposit or on a receipt into another account; the confirm reaches the Action,
    // which refuses it under the claim's lock.
    if ($lands === 'deposit') {
        app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-11-10'),
            PaymentMethod::BankTransfer, FeePayments::account(), '7729 0415'));
    } else {
        FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: '7729 0415');
    }
    $payments = FeePayment::query()->count();
    $screen->call('confirm')->assertHasErrors('formError');

    expect(FeePayment::query()->count())->toBe($payments)
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting);
})->with(['on a deposit' => 'deposit', 'on a receipt into another account' => 'receipt']);

it('rejects with a reason and moves the claim to the rejected tab', function (): void {
    ['pema' => $pema] = csqSchool();
    $claim = csqClaim($pema);

    $screen = Livewire::test(Index::class);
    // Reject asks first, with the reason in the dialog (browser test M18); a reject sent with no question open does
    // nothing. A blank reason is refused in the dialog, which stays open.
    $screen->call('open', $claim->id)->assertSeeHtml('wire:click="askReject"')->assertDontSeeHtml('wire:model="reason"')
        ->set('reason', 'Not on the statement')->call('reject')->assertSet('openId', $claim->id);
    expect($claim->fresh()?->status)->toBe(ClaimStatus::Waiting);
    $screen->call('askReject')->assertSet('asking', 'reject')->assertSet('reason', '')
        ->assertSee(__('fees.claims.reject_ask', ['child' => $pema->fullName()]))
        ->call('reject')->assertSet('asking', 'reject')->assertHasErrors('reason');
    expect($claim->fresh()?->status)->toBe(ClaimStatus::Waiting);

    $screen->set('reason', 'No such journal number on the statement')
        ->call('reject')
        ->assertHasNoErrors();
    $screen->assertSee(__('fees.claims.rejected'))
        ->assertDontSee($pema->fullName())
        ->set('tab', 'rejected')
        ->assertSee($pema->fullName())
        ->assertSee('No such journal number on the statement');

    expect($claim->fresh()?->status)->toBe(ClaimStatus::Rejected)
        ->and(FeePayment::query()->count())->toBe(0);
});

it('shows proof found already recorded as already recorded, with the receipt, not as rejected (owner decision D5a)', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = csqSchool();
    // The office typed Pema's payment in while her proof waited, by the same journal number.
    $web = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-14', ref: '7729-0415');
    $claim = csqClaim($pema, attributes: ['journal_number' => '7729 0415', 'journal_key' => '77290415']);
    // Dawa's proof is plainly not matched; another's payment, found recorded and voided since, reads as plain too (5b).
    csqClaim($dawa, 'Sonam Dorji');
    $voided = FeePayments::record([[$dawa->id, 500]], on: '2026-11-13', ref: 'MB-2002');
    $old = FeePaymentClaim::factory()->alreadyRecorded($voided, 'Recorded before')->create(['student_id' => $dawa->id]);
    app(VoidPayment::class)->handle($voided, 'Entered twice');

    $screen = Livewire::test(Index::class);
    $screen->call('open', $claim->id)->call('askReject')->set('reason', 'Already in the books')->call('reject')->assertHasNoErrors();
    $screen->assertSee(__('fees.claims.already_recorded_saved', ['receipt' => $web->receipt_no]))
        ->assertDontSee(__('fees.claims.rejected'));
    $dawaClaim = FeePaymentClaim::query()->where('student_id', $dawa->id)->where('status', ClaimStatus::Waiting)->sole();
    $screen->call('open', $dawaClaim->id)->call('askReject')->set('reason', 'No such journal number')->call('reject')
        ->assertSee(__('fees.claims.rejected'));

    $html = $screen->set('tab', 'rejected')->html();
    expect(substr_count($html, __('fees.claims.already_recorded')))->toBe(1)
        ->and($html)->toContain($web->receipt_no)
        ->and($html)->toContain(e(ReceiptLinks::page($web)))
        ->and($html)->toContain('Already in the books')
        ->and($html)->toContain('No such journal number')
        ->and($html)->toContain('Recorded before')
        ->and($html)->not->toContain((string) $voided->receipt_no)
        ->and($old->fresh()?->status)->toBe(ClaimStatus::Rejected)
        // Its tab does not call an already recorded claim "Not matched" alone (phase review M5).
        ->and($html)->toContain('Not matched or already recorded');
});

it('closes the panel, keeping the message, when another clerk checked the claim meanwhile', function (): void {
    // Review minor 9: Confirm and Reject are not offered again on a claim that is no longer waiting.
    ['pema' => $pema, 'dawa' => $dawa] = csqSchool();
    foreach (['confirm' => csqClaim($pema), 'reject' => csqClaim($dawa, 'Karma Wangmo')] as $action => $claim) {
        $screen = Livewire::test(Index::class)->call('open', $claim->id)->set('account', FeePayments::account('1100'))
            ->call($action === 'confirm' ? 'askConfirm' : 'askReject')->set('reason', 'Not on the statement');
        $claim->forceFill(['status' => ClaimStatus::Rejected, 'reject_reason' => 'Checked by another clerk', 'checked_at' => now(), 'checked_by_user_id' => User::factory()->create()->id])->save();

        $screen->call($action)
            ->assertSet('openId', null)
            ->assertSet('asking', '')
            ->assertSee(__('fees.claim.not_waiting'))
            ->assertDontSeeHtml('wire:click="askConfirm"')
            ->assertDontSeeHtml('wire:click="askReject"');
        expect($claim->fresh()?->reject_reason)->toBe('Checked by another clerk');
    }
    expect(FeePayment::query()->count())->toBe(0);
});

it('hides Confirm from a holder of fees.claim.verify without fees.payment.record', function (): void {
    // Plan N4: such a custom role may reject, never confirm.
    ['pema' => $pema, 'dawa' => $dawa] = csqSchool();
    $claim = csqClaim($pema);
    $second = csqClaim($dawa, 'Karma Wangmo');
    csqAs(User::factory()->create(), ['fees.claim.verify']);

    Livewire::test(Index::class)
        ->call('open', $claim->id)
        ->assertDontSeeHtml('wire:click="askConfirm"')
        ->assertSeeHtml('wire:click="askReject"')
        // Nor the receiving accounts, which are fees.setup.manage's.
        ->assertDontSee(__('fees.claims.accounts.title'))
        ->call('confirm')
        ->assertForbidden();
    Livewire::test(Index::class)->call('open', $claim->id)->call('askConfirm')->assertForbidden();

    Livewire::test(Index::class)->call('saveAccounts')->assertForbidden();

    expect($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(0);

    Livewire::test(Index::class)->call('open', $second->id)->call('askReject')->set('reason', 'Not on the statement')->call('reject')->assertHasNoErrors();
    expect($second->fresh()?->status)->toBe(ClaimStatus::Rejected);
});

it('saves the receiving accounts and refuses a cash or archived account', function (): void {
    csqSchool();
    $bank = FeePayments::account('1100');
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');

    $screen = Livewire::test(Index::class);
    $screen->assertSee(__('fees.claims.accounts.title'))
        ->set('mbobAccount', $other->id)
        ->set('mpayAccount', $bank)
        ->call('saveAccounts')
        ->assertHasNoErrors();
    $screen->assertSee(__('fees.claims.accounts.saved'));

    expect(app(ClaimAccounts::class)->defaultFor(PaymentMethod::Mbob))->toBe($other->id)
        ->and(app(ClaimAccounts::class)->defaultFor(PaymentMethod::Mpay))->toBe($bank);

    // Cash on hand takes no mBoB payment: refused under its field, and nothing saved.
    $screen->set('mbobAccount', FeePayments::account('1010'))->call('saveAccounts')->assertHasErrors('mbobAccount');
    expect(refusedWith(fn () => app(SaveClaimAccounts::class)->handle(FeePayments::account('1010'), $bank)))->toBe('mbob_account|fees.claim.account_invalid')
        ->and(app(ClaimAccounts::class)->defaultFor(PaymentMethod::Mbob))->toBe($other->id);

    // An archived bank is no longer offered.
    $spare = app(AddBankAccount::class)->handle('Druk PNB Bank');
    app(ArchiveAccount::class)->handle(LedgerAccount::query()->findOrFail($spare->id));
    expect(refusedWith(fn () => app(SaveClaimAccounts::class)->handle($bank, $spare->id)))->toBe('mpay_account|fees.claim.account_invalid');
    $screen->set('mbobAccount', $bank)->set('mpayAccount', $spare->id)->call('saveAccounts')->assertHasErrors('mpayAccount');

    // Blank clears a setting: the clerk then picks the account each time.
    $screen->set('mbobAccount', '')->set('mpayAccount', $bank)->call('saveAccounts')->assertHasNoErrors();
    expect(app(ClaimAccounts::class)->defaultFor(PaymentMethod::Mbob))->toBeNull()
        ->and(SchoolSetting::query()->where('key', 'fees.claims.mbob_account')->value('value'))->toBeNull();

    // Who may is asked first: someone without fees.setup.manage learns nothing of the accounts typed.
    csqAs(User::factory()->create(), ['fees.claim.verify']);
    expect(fn () => app(SaveClaimAccounts::class)->handle(FeePayments::account('1010'), $bank))->toThrow(AuthorizationException::class);
});

it('counts waiting claims on the accountant\'s home', function (): void {
    ['school' => $school, 'pema' => $pema, 'dawa' => $dawa] = csqSchool();
    csqClaim($pema);
    csqClaim($dawa, 'Karma Wangmo');
    FeePaymentClaim::factory()->rejected()->create(['student_id' => $pema->id]);

    $card = app(ClaimsHomeCard::class);
    expect($card->permission())->toBe('fees.claim.verify')
        ->and($card->items(AccessContext::current() ?? throw new LogicException('no access')))->toBe([
            ['label' => 'Payment proof to check', 'count' => 2, 'url' => route('fees.claims', ['school' => $school])],
        ]);

    http()->get(route('school.home', ['school' => $school]))->assertOk()->assertSee('Payment proof to check');
});

it('refuses the screen to a facilitator and while fees are off', function (): void {
    ['school' => $school, 'accountant' => $accountant] = csqSchool();
    $path = "/s/{$school->slug}/fees/claims";

    http()->actingAs($accountant, 'web')->get($path)->assertOk()->assertSee(__('fees.claims.title'))->assertSee(__('fees.nav.claims'));
    http()->actingAs($accountant, 'web')->get($path.'?tab=rejected')->assertOk();

    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    http()->actingAs($facilitator, 'web')->get($path)->assertForbidden();

    ActsInSchool::signedIn($school, ActsInSchool::setupAdmin($school));
    app(SwitchModule::class)->handle('fees', false);
    ActsInSchool::none();
    http()->actingAs($accountant, 'web')->get($path)->assertNotFound();
});
