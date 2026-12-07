<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Statements;

use App\Modules\Banking\Actions\ImportStatement;
use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Parsers\StatementBalances;
use App\Modules\Banking\Support\BankingAccounts;
use App\Modules\Banking\Support\OverlapConfirmation;
use App\Modules\Banking\Support\StatementLineTable;
use App\Modules\Banking\Support\StatementPeriod;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * `/banking/statements/import` (design 7.2 "Import statement"; plan F2): choose the bank account, upload its statement
 * (CSV or Excel, read with the account's saved format), and, when the format has no balance cells, type the opening
 * and closing balances. The statement's period (review I-1): left empty, Check fills it with the first and last line
 * dates; the accountant may move the end later (to the month's last day) or the start earlier, and Checks again. A new
 * account or file empties it. Check shows the preview (ImportStatement::preview(): the balance check, each line new or
 * already imported, "n new, m already imported", a gap after the last statement, a start before the books'
 * switch-over date, the first lines); when new lines are dated inside a period already imported it says how many and
 * asks for the tick "these are new lines, import them". Import imports it (ImportStatement::handle(), which reads the
 * upload again: the preview is for the eye only, made once a request, and nothing it read is kept on the page). A
 * large statement is imported in the background and the statements list says when it is done.
 * banking.statement.import, checked on every request.
 */
#[Layout('ui::layouts.school')]
class Import extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** The methods this screen writes through (ScreenPermissionsTest walks them). */
    public const array SUBMITS = ['check', 'importStatement'];

    /** The lines the preview shows. */
    public const int PREVIEW_LINES = 50;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['opening' => 'openingAmount', 'bank_account' => 'account', 'period_from' => 'periodFrom', 'period_to' => 'periodTo'];

    /** The bank account's details row id (`?account=` preselects it). */
    #[Url]
    public string $account = '';

    public ?TemporaryUploadedFile $file = null;

    public string $openingAmount = '';

    public string $openingSign = 'credit';

    public string $closingAmount = '';

    public string $closingSign = 'credit';

    /** The statement's first day, `Y-m-d`; '' for the first line's date. */
    public string $periodFrom = '';

    /** The statement's last day, `Y-m-d`; '' for the last line's date. */
    public string $periodTo = '';

    /** The tick "these are new lines, import them", for new lines inside a period already imported. */
    public bool $overlapConfirmed = false;

    /** Whether the page shows the preview of what is on the form now. */
    #[Locked]
    public bool $checked = false;

    /** The SHA-256 of the file checked, and how many new lines inside an imported period it showed: what the tick confirms. */
    #[Locked]
    public string $checkedSha = '';

    #[Locked]
    public int $checkedOverlap = 0;

    /** @var array<string, mixed>|null this request's preview, made once */
    private ?array $preview = null;

    /** @var array<string, string>|null the live banks, read once a request */
    private ?array $banks = null;

    public function boot(): void
    {
        $this->requirePermission(BankingPermission::STATEMENT);
    }

    public function updated(string $name): void
    {
        if ($name === 'account' || $name === 'file') {
            // Another statement: its period is read from its own lines again.
            $this->periodFrom = '';
            $this->periodTo = '';
        }
        if ($name !== 'overlapConfirmed') {
            $this->checked = false;
            $this->overlapConfirmed = false;
            $this->checkedSha = '';
            $this->checkedOverlap = 0;
        }
    }

    public function check(): void
    {
        $this->checked = false;
        $this->preview = null;
        $this->checked = $this->handleFieldErrors(function (): bool {
            $this->preview = $this->makePreview();
            $this->checkedSha = is_string($this->preview['sha256']) ? $this->preview['sha256'] : '';
            $this->checkedOverlap = is_int($this->preview['overlap']) ? $this->preview['overlap'] : 0;
            // An end left empty shows the lines' own date, for the accountant to keep or move.
            $this->periodFrom = $this->periodFrom === '' && is_string($this->preview['from']) ? $this->preview['from'] : $this->periodFrom;
            $this->periodTo = $this->periodTo === '' && is_string($this->preview['to']) ? $this->preview['to'] : $this->periodTo;

            return true;
        }, fields: self::FIELDS) === true;
    }

    public function importStatement(): void
    {
        $done = $this->handleFieldErrors(function (): BankStatement|BankStatementImport {
            // Only what was checked, as it was checked: the tick confirms that file and that count.
            if (! $this->checked) {
                throw new FieldError('file', 'banking.statement.check_first');
            }
            [$account, $file] = $this->chosen();
            $confirmed = $this->overlapConfirmed ? new OverlapConfirmation($this->checkedSha, $this->checkedOverlap) : null;

            return app(ImportStatement::class)->handle($account, $file, $this->balances($account), $confirmed, $this->period());
        }, fields: self::FIELDS);

        if ($this->refusedKey === 'banking.statement.overlap_unconfirmed') {
            // The count changed since the check (or nothing was ticked): the tick is cleared, the preview made again
            // with the new count, and the person asked at the tick to look and tick again knowingly.
            $message = (string) $this->refusedMessage;
            $ticked = $this->overlapConfirmed;
            $this->overlapConfirmed = false;
            $this->check();
            $this->addError('overlapConfirmed', $ticked ? (string) __('banking.statement.overlap_changed', ['count' => (string) $this->checkedOverlap]) : $message);
        }
        if ($done !== null) {
            // Stored now; the Action has deleted Livewire's temporary copy.
            $this->file = null;
        }
        if ($done instanceof BankStatement) {
            session()->flash('status', __('banking.statement.imported', ['new' => $done->new_line_count, 'known' => $done->knownLineCount()]));
            $this->redirectRoute('banking.statements.show', ['school' => app(CurrentSchool::class)->require(), 'statement' => $done->id]);
        } elseif ($done instanceof BankStatementImport) {
            $this->finishSave(__('banking.statement.queued'), 'banking.statements');
        }
    }

    /**
     * The chosen account and the upload.
     *
     * @return array{BankAccount, TemporaryUploadedFile}
     */
    private function chosen(): array
    {
        $account = Str::isUuid($this->account) ? BankAccount::query()->find($this->account) : null;
        if ($account === null || ! isset($this->banks()[$account->ledger_account_id])) {
            throw new FieldError('bank_account', 'banking.statement.account_required');
        }

        return [$account, $this->file ?? throw new FieldError('file', 'banking.statement.file_required')];
    }

    /** The typed balances, when the account's format reads none from the file and both are typed. */
    private function balances(BankAccount $account): ?StatementBalances
    {
        if ($account->readsBalances()) {
            return null;
        }
        $opening = $this->moneyOrNull('openingAmount');
        $closing = $this->moneyOrNull('closingAmount');

        return $opening === null || $closing === null ? null
            : new StatementBalances($opening, BalanceSign::tryFrom($this->openingSign) ?? BalanceSign::Credit, $closing, BalanceSign::tryFrom($this->closingSign) ?? BalanceSign::Credit);
    }

    /**
     * The period typed, each end null when left empty (the lines' own date); an end that is not a date is refused on
     * its field (re-review minor 8).
     */
    private function period(): StatementPeriod
    {
        $from = FieldInput::date($this->periodFrom, new FieldError('period_from', 'banking.statement.period_from_invalid'));
        $to = FieldInput::date($this->periodTo, new FieldError('period_to', 'banking.statement.period_to_invalid'));

        return new StatementPeriod($from === null ? null : CarbonImmutable::parse($from), $to === null ? null : CarbonImmutable::parse($to));
    }

    /** @return array<string, string> */
    private function banks(): array
    {
        return $this->banks ??= app(BankingAccounts::class)->banks();
    }

    /**
     * The preview of what is on the form now, as the page shows it.
     *
     * @return array<string, mixed>
     */
    private function makePreview(): array
    {
        [$account, $file] = $this->chosen();
        $preview = app(ImportStatement::class)->preview($account, $file, $this->balances($account), $this->period());
        $statement = $preview['statement'];
        $balances = $statement->balances;
        $rows = [];
        foreach (array_slice($statement->lines, 0, self::PREVIEW_LINES) as $i => $line) {
            $rows[] = StatementLineTable::read($line, $preview['known_lines'][$i] ?? false);
        }

        return [
            'sha256' => $preview['sha256'],
            'period' => ReportDates::rangeText($statement->from, $statement->to, 'banking.statement.period'),
            'from' => $statement->from->toDateString(),
            'to' => $statement->to->toDateString(),
            'opening' => $balances === null ? '' : $balances->openingSign->shown($balances->opening),
            'closing' => $balances === null ? '' : $balances->closingSign->shown($balances->closing),
            'agrees' => $preview['agrees'],
            'mismatchRow' => $preview['mismatch_row'],
            'orderDisagrees' => $preview['order_disagrees'],
            'new' => $preview['new'],
            'known' => $preview['known'],
            'overlap' => $preview['overlap'],
            'gap' => $preview['gap'] === null ? null : ReportDates::rangeText($preview['gap']['from'], $preview['gap']['to'], 'banking.statement.period'),
            'beforeSwitchOver' => $preview['before_switch_over'],
            'openingDiffers' => $preview['opening_differs'] === null ? null : BalanceSign::of($preview['opening_differs'])->shown($preview['opening_differs']->abs()),
            'count' => count($statement->lines),
            'rows' => $rows,
        ];
    }

    /**
     * This request's preview while the page is checked (made once; null when it can no longer be made, and the
     * page shows Check again).
     *
     * @return array<string, mixed>|null
     */
    private function preview(): ?array
    {
        if (! $this->checked) {
            return null;
        }

        try {
            return $this->preview ??= $this->makePreview();
        } catch (FieldError) {
            return null;
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $accounts = BankAccount::query()->whereIn('ledger_account_id', array_keys($this->banks()))->orderBy('bank_name')->orderBy('id')->get();
        $options = [];
        foreach ($accounts as $row) {
            $options[$row->id] = $this->banks()[$row->ledger_account_id];
        }
        $chosen = $accounts->firstWhere('id', $this->account);

        return view('banking::livewire.statements.import', [
            'accounts' => $options,
            'needsBalances' => $chosen instanceof BankAccount && ! $chosen->readsBalances(),
            'noFormat' => $chosen instanceof BankAccount && ! $chosen->hasFormat(),
            'formatUrl' => $chosen instanceof BankAccount && $this->may(BankingPermission::ACCOUNT)
                ? route('banking.accounts.format', ['school' => $school, 'account' => $chosen->id]) : null,
            'signs' => [BalanceSign::Credit->value => (string) __(BalanceSign::Credit->labelKey()), BalanceSign::Overdrawn->value => (string) __(BalanceSign::Overdrawn->labelKey())],
            'preview' => $this->preview(),
            'columns' => StatementLineTable::columns(withState: true),
            'backUrl' => route('banking.statements', ['school' => $school]),
        ])->title(__('banking.statement.import_title'));
    }
}
