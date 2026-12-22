<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Claims;

use App\Modules\Fees\Actions\ConfirmPaymentClaim;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\RejectPaymentClaim;
use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Actions\SaveClaimAccounts;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\DuplicateWarningKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\ClaimJournal;
use App\Modules\Fees\Queries\ClaimQueue;
use App\Modules\Fees\Queries\DuplicateReference;
use App\Modules\Fees\Queries\DuplicateWarning;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Support\ClaimAccounts;
use App\Modules\Fees\Support\DepositAccounts;
use App\Modules\Fees\Support\ReceiptLinks;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\OffersPostOnToday;
use App\Platform\Ui\Forms\OpensFiles;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/claims` (F6): the payment proof parents send from the app (fees.claim.verify, checked on every request).
 * Waiting, oldest sent first: the child (name, class and section, admission number), what the child owes now, the
 * amount, method, journal number and paid date the parent gave, who sent it and when, the note, and the screenshot
 * (opened in a new tab by a 5-minute link signed when it is clicked, so a queue left open still opens it: F6-m1). Check
 * opens a claim: the account to confirm it into (those RecordPayment takes for its method, the receiving account set
 * for the method first, ClaimAccounts), the duplicate finding for that account (DuplicateReference: the refusal
 * RecordPayment would give, and the warnings; ClaimJournal: a standing payment into another account, which
 * ConfirmPaymentClaim refuses too, P81, P82), and what is checked (the amount and method, the journal number, the paid
 * date, who sent it and the screenshot: browser test M17), Confirm and Reject. Each asks first in a dialog (browser test
 * M18, AsksToConfirm): Confirm names the amount, the child and the account (it posts a receipt); Reject takes the reason
 * there. A confirm or reject sent with no question open about the claim opened does nothing.
 *
 * Confirm is shown only to a holder of fees.payment.record as well (plan N4) and refused to anyone else. It calls
 * ConfirmPaymentClaim; a refusal shows above the panel's buttons; after a closed-month refusal "Post on today's date
 * instead" is offered for that claim, as on the payment form. A confirm stores the receipt once it has committed
 * (RenderReceipt) and says "Confirmed. Receipt ...", with Print receipt. Confirmed and Not matched list what was
 * checked, newest first, with the receipt or the reason; proof found already recorded (P123) shows "Already
 * recorded" with that payment's receipt while it stands, not as rejected (owner decision D5a). The receiving accounts are set here by holders of
 * fees.setup.manage (SaveClaimAccounts).
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use AsksToConfirm, HandlesFieldErrors, OffersPostOnToday, OpensFiles, RequiresPermission;

    /** The writes (the forms walk in ScreenPermissionsTest): each acts on the claim opened, or the accounts typed. */
    public const array SUBMITS = ['confirm', 'reject', 'saveAccounts'];

    /** How many claims a tab lists at most. */
    public const int SHOWN = 200;

    /** @var list<string> */
    public const array TABS = ['waiting', 'confirmed', 'rejected'];

    #[Url(except: 'waiting')]
    public string $tab = 'waiting';

    /** The waiting claim opened in the panel. */
    #[Locked]
    public ?string $openId = null;

    /** The account the opened claim is confirmed into. */
    public string $account = '';

    /** The receiving accounts, as chosen ('' for none). */
    public string $mbobAccount = '';

    public string $mpayAccount = '';

    /** The payment the last confirm made here, for Print receipt. */
    #[Locked]
    public ?string $confirmedPaymentId = null;

    /** @var array{string, array{refusal: string|null, elsewhere: string|null, warnings: list<string>}}|null this request's numberCheck(), with the claim and account it is of (not kept between requests; nothing is written between askConfirm() and the render) */
    private ?array $numberMemo = null;

    public function boot(): void
    {
        $this->requirePermission(FeesPermission::CLAIM_VERIFY);
    }

    public function mount(): void
    {
        $this->keepKnownTab();
        $accounts = app(ClaimAccounts::class);
        $this->mbobAccount = $accounts->defaultFor(PaymentMethod::Mbob) ?? '';
        $this->mpayAccount = $accounts->defaultFor(PaymentMethod::Mpay) ?? '';
    }

    public function updatedTab(): void
    {
        $this->keepKnownTab();
        $this->closeAndForgetReceipt();
    }

    /** Opens waiting claim $claimId in the panel: its account preset, no reason, nothing offered yet. */
    public function open(string $claimId): void
    {
        // Asked here too, not only in boot() (review minor 6): a mounted page must not outlive the grant.
        $this->requirePermission(FeesPermission::CLAIM_VERIFY);
        $claim = Str::isUuid($claimId) ? FeePaymentClaim::query()->where('status', ClaimStatus::Waiting)->find($claimId) : null;
        abort_if($claim === null, 404);

        $this->closeAndForgetReceipt();
        $this->openId = $claim->id;
        $options = app(DepositAccounts::class)->forMethod($claim->method);
        $this->account = app(ClaimAccounts::class)->defaultFor($claim->method) ?? (count($options) === 1 ? (string) array_key_first($options) : '');
    }

    /**
     * Opens claim $claimId's screenshot in a new tab, by a link signed now (OpensFiles), on any tab: a link signed when
     * the page was drawn would have expired on a queue left open (F6-m1). A claim not in this school is not found.
     */
    public function openScreenshot(string $claimId): void
    {
        $this->requirePermission(FeesPermission::CLAIM_VERIFY);
        $claim = Str::isUuid($claimId) ? FeePaymentClaim::query()->with('screenshot')->find($claimId) : null;
        abort_if($claim === null, 404);

        $this->openFileInTab($claim->screenshot);
    }

    public function close(): void
    {
        $this->stopAsking();
        $this->reset('openId', 'account');
        $this->clearPostOnToday();
    }

    /** Asks to confirm the claim opened into the account chosen; with no account chosen, says so under it instead. */
    public function askConfirm(): void
    {
        $this->requirePermission(FeesPermission::CLAIM_VERIFY);
        $this->requirePermission(FeesPermission::PAYMENT_RECORD);
        $claim = $this->opened();
        if ($claim === null || ! $this->attempt(fn () => $this->chosenAccount(), fields: ['deposit_account_id' => 'account'])) {
            return;
        }
        // A number the confirm would refuse (shown in the panel, which then offers no Confirm): nothing is asked.
        if (self::refused($this->numberCheck($claim))) {
            return;
        }
        $this->ask('confirm', $claim->id);
    }

    /** Asks to reject the claim opened, with the reason the parent reads. */
    public function askReject(): void
    {
        $this->requirePermission(FeesPermission::CLAIM_VERIFY);
        $claim = $this->opened();
        if ($claim !== null) {
            $this->ask('reject', $claim->id);
        }
    }

    /** The dialog's confirm: confirms the claim it was opened for. A refusal shows in the panel, the dialog closed. */
    public function confirm(): void
    {
        $this->requirePermission(FeesPermission::CLAIM_VERIFY);
        $this->requirePermission(FeesPermission::PAYMENT_RECORD);
        $claim = $this->opened();
        if ($claim === null || $this->asked('confirm') !== $claim->id) {
            return;
        }

        $payment = $this->handleFieldErrors(fn (): FeePayment => app(ConfirmPaymentClaim::class)->handle($claim, $this->chosenAccount(), $this->postOnToday), fields: ['deposit_account_id' => 'account']);

        if ($payment === null) {
            $this->closeKeepingErrors();
            // Only a closed month the paid date is in is answered by posting on today's date (D19), as on the form.
            $this->offerPostOnTodayAfter(RecordPayment::PERIOD_CLOSED);
            $this->closeIfChecked();

            return;
        }

        // Stored after the confirm committed; a failure leaves the payment and queues a retry.
        app(RenderReceipt::class)->handle($payment);
        $this->close();
        $this->confirmedPaymentId = $payment->id;
        $this->showSaved(__('fees.claims.confirmed', ['receipt' => $payment->receipt_no]));
    }

    /**
     * The dialog's confirm: rejects the claim it was opened for with the reason typed. A blank reason is refused in the
     * dialog, which stays open; any other refusal shows in the panel, the dialog closed.
     */
    public function reject(): void
    {
        $this->requirePermission(FeesPermission::CLAIM_VERIFY);
        $claim = $this->opened();
        if ($claim === null || $this->asked('reject') !== $claim->id) {
            return;
        }

        if ($this->attempt(fn () => app(RejectPaymentClaim::class)->handle($claim, $this->reason))) {
            $this->closeAndForgetReceipt();
            // Found already recorded (P123): said so, with its receipt, not "rejected" (owner decision D5a).
            $recorded = $claim->refresh()->alreadyRecordedAs();
            $this->showSaved($recorded === null ? __('fees.claims.rejected') : __('fees.claims.already_recorded_saved', ['receipt' => $recorded->receipt_no]));

            return;
        }
        if ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
        $this->closeIfChecked();
    }

    public function saveAccounts(): void
    {
        $this->requirePermission(FeesPermission::CLAIM_VERIFY);
        $this->requirePermission(FeesPermission::SETUP);

        $blankIsNull = fn (string $id): ?string => trim($id) === '' ? null : trim($id);
        if ($this->attempt(fn () => app(SaveClaimAccounts::class)->handle($blankIsNull($this->mbobAccount), $blankIsNull($this->mpayAccount)))) {
            $this->showSaved(__('fees.claims.accounts.saved'));
        }
    }

    public function render(): View
    {
        $claims = match ($this->tab) {
            'confirmed' => ClaimQueue::checked(ClaimStatus::Confirmed),
            'rejected' => ClaimQueue::checked(ClaimStatus::Rejected),
            default => ClaimQueue::waiting(),
        };
        $total = (clone $claims)->reorder()->count();
        $list = $claims->limit(self::SHOWN)->get();
        $open = Outstanding::openCharges(array_values(array_unique($list->map(fn (FeePaymentClaim $claim): string => $claim->student_id)->all())));
        // What money paid on the claim's day would settle (final review B, M9): the net price on a charge whose offer
        // that day is in time, so a claim paid in time is not shown beside the full price.
        $owes = fn (FeePaymentClaim $claim): Money => Outstanding::totals([$claim->student_id => $open[$claim->student_id] ?? []], CarbonImmutable::parse($claim->paid_on->toDateString()))[$claim->student_id];
        $opened = $this->tab === 'waiting' ? $this->opened() : null;
        $confirmed = $this->confirmedPaymentId === null ? null : FeePayment::query()->find($this->confirmedPaymentId);
        $mayRecord = $this->may(FeesPermission::PAYMENT_RECORD);
        $maySetup = $this->may(FeesPermission::SETUP);

        return view('fees::livewire.claims.index', [
            'tabs' => self::TABS,
            'tabLabels' => [
                'waiting' => __('fees.claims.tab.waiting'),
                'confirmed' => __('fees.claims.tab.confirmed'),
                'rejected' => __('fees.claims.tab.rejected'),
            ],
            'rows' => $list->map(fn (FeePaymentClaim $claim): array => $this->row($claim, $owes($claim)))->all(),
            'total' => $total,
            'emptyTitle' => match ($this->tab) {
                'confirmed' => __('fees.claims.none.confirmed'),
                'rejected' => __('fees.claims.none.rejected'),
                default => __('fees.claims.none.waiting'),
            },
            'opened' => $opened === null ? null : $this->panel($opened, $this->row($opened, $owes($opened))),
            'mayConfirm' => $mayRecord,
            'maySetup' => $maySetup,
            'mbobOptions' => $maySetup ? app(DepositAccounts::class)->forMethod(PaymentMethod::Mbob) : [],
            'mpayOptions' => $maySetup ? app(DepositAccounts::class)->forMethod(PaymentMethod::Mpay) : [],
            'printUrl' => $confirmed === null ? null : ReceiptLinks::print($confirmed),
        ])->title(__('fees.claims.title'));
    }

    private function keepKnownTab(): void
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'waiting';
    }

    /**
     * After a refusal: when another clerk checked the claim meanwhile (`fees.claim.not_waiting`), the panel closes, so
     * Confirm and Reject are not offered on it again (review minor 9). The message stays, shown above the tabs.
     */
    private function closeIfChecked(): void
    {
        if ($this->refusedKey === 'fees.claim.not_waiting') {
            $this->closeKeepingErrors();
            $this->reset('openId', 'account');
            $this->clearPostOnToday();
        }
    }

    /** The panel closed, and Print receipt for the last confirm gone with it (P92). */
    private function closeAndForgetReceipt(): void
    {
        $this->close();
        $this->confirmedPaymentId = null;
    }

    /** The account chosen to confirm into, refused under its select when none is. */
    private function chosenAccount(): string
    {
        return Str::isUuid($this->account) ? $this->account : throw new FieldError('deposit_account_id', 'fees.payment.deposit_account_invalid');
    }

    /**
     * The claim's number checked into the account chosen, read once a request: the payment form's own refusal
     * (DuplicateReference), the school-wide one (ClaimJournal::usedElsewhere(): a payment into another account, or a
     * security deposit), and the payments' warnings. The payments' warnings only: the waiting proof with this number
     * (the finding's claimWaiting) is this claim. A deposit's is the refusal `elsewhere`, which says what to do; its
     * warning would offer the payment form's "same transfer" tick, which a claim has not (pilot browser test, Major 2).
     * With no account chosen, nothing.
     *
     * @return array{refusal: string|null, elsewhere: string|null, warnings: list<string>}
     */
    private function numberCheck(FeePaymentClaim $claim): array
    {
        $key = $claim->id.'|'.$this->account;
        if ($this->numberMemo === null || $this->numberMemo[0] !== $key) {
            $check = ['refusal' => null, 'elsewhere' => null, 'warnings' => []];
            if (Str::isUuid($this->account)) {
                $finding = DuplicateReference::lookup($this->account, $claim->method, $claim->journal_number);
                $check = [
                    'refusal' => $finding->refusal?->message(),
                    'elsewhere' => ClaimJournal::usedElsewhere($claim->journal_key, $this->account)?->message(),
                    'warnings' => array_values(array_map(fn (DuplicateWarning $warning): string => $warning->message(),
                        array_filter($finding->warnings, fn (DuplicateWarning $warning): bool => $warning->kind !== DuplicateWarningKind::Deposit))),
                ];
            }
            $this->numberMemo = [$key, $check];
        }

        return $this->numberMemo[1];
    }

    /**
     * Whether the confirm would refuse the number (numberCheck()): the panel then offers no Confirm, and askConfirm()
     * asks nothing.
     *
     * @param  array{refusal: string|null, elsewhere: string|null}  $check
     */
    private static function refused(array $check): bool
    {
        return $check['refusal'] !== null || $check['elsewhere'] !== null;
    }

    /** The claim open in the panel, while it is still there to check. */
    private function opened(): ?FeePaymentClaim
    {
        return $this->openId === null ? null : FeePaymentClaim::query()->with('student')->find($this->openId);
    }

    /**
     * @return array{id: string, child: string, section: string, admissionNo: string, owes: string, amount: string, method: string, journal: string, paidOn: string, sentBy: string, sentAt: string, note: string|null, receipt: array{no: string, url: string}|null, recorded: array{no: string, url: string}|null, reason: string|null, checkedAt: string|null}
     */
    private function row(FeePaymentClaim $claim, Money $owes): array
    {
        $clock = app(SchoolClock::class);
        $section = $claim->student->currentEnrolment?->currentPlacement?->section;
        $recorded = $claim->alreadyRecordedAs();

        return [
            'id' => $claim->id,
            'child' => $claim->student->fullName(),
            'section' => $section?->label() ?? '',
            'admissionNo' => (string) $claim->student->admission_no,
            'owes' => $owes->format(),
            'amount' => $claim->amount->format(),
            'method' => (string) __('fees.payment.method.'.$claim->method->value),
            'journal' => $claim->journal_number,
            'paidOn' => $claim->paid_on->format('j M Y'),
            'sentBy' => $claim->sentBy->name,
            'sentAt' => $clock->local($claim->sent_at)->format('j M Y, H:i'),
            'note' => $claim->note,
            'receipt' => $claim->payment === null ? null : ['no' => $claim->payment->receipt_no, 'url' => ReceiptLinks::page($claim->payment)],
            'recorded' => $recorded === null ? null : ['no' => $recorded->receipt_no, 'url' => ReceiptLinks::page($recorded)],
            'reason' => $claim->reject_reason,
            'checkedAt' => $claim->checked_at === null ? null : $clock->local($claim->checked_at)->format('j M Y, H:i'),
        ];
    }

    /**
     * The opened claim's panel: who it is for, what is checked (its row: the amount, method, journal number, paid date
     * and sender; browser test M17), the accounts offered, the duplicate finding for the account chosen, and what the
     * dialog asks.
     *
     * @param  array{child: string, amount: string, method: string, journal: string, paidOn: string, sentBy: string, sentAt: string, note: string|null}  $row
     * @return array{id: string, child: string, amount: string, method: string, journal: string, paidOn: string, sentBy: string, sentAt: string, note: string|null, accountOptions: array<string, string>, refusal: string|null, elsewhere: string|null, refused: bool, warnings: list<string>, question: string|null}
     */
    private function panel(FeePaymentClaim $claim, array $row): array
    {
        $check = $this->numberCheck($claim);
        $options = app(DepositAccounts::class)->forMethod($claim->method);
        $question = match ($this->asked('confirm') === $claim->id ? 'confirm' : ($this->asked('reject') === $claim->id ? 'reject' : '')) {
            'confirm' => (string) __('fees.claims.confirm_ask', ['amount' => $row['amount'], 'child' => $row['child'], 'account' => $options[$this->account] ?? '']),
            'reject' => (string) __('fees.claims.reject_ask', ['child' => $row['child']]),
            default => null,
        };

        return [
            'id' => $claim->id,
            'child' => $row['child'],
            'amount' => $row['amount'],
            'method' => $row['method'],
            'journal' => $row['journal'],
            'paidOn' => $row['paidOn'],
            'sentBy' => $row['sentBy'],
            'sentAt' => $row['sentAt'],
            'note' => $row['note'],
            'accountOptions' => $options,
            'refusal' => $check['refusal'],
            'elsewhere' => $check['elsewhere'],
            'refused' => self::refused($check),
            'warnings' => $check['warnings'],
            'question' => $question,
        ];
    }
}
