<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Statements;

use App\Modules\Banking\Actions\ImportStatement;
use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Livewire\Accounts\Format;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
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
 * and closing balances. Check shows the preview (ImportStatement::preview(): the balance check, "n new, m already
 * imported", a gap after the last statement, a start before the books' switch-over date, the first lines); Import
 * imports it (ImportStatement::handle(), which reads the upload again: the preview is for the eye only, and nothing it
 * read is kept on the page). A large statement is imported in the background and the statements list says when it is
 * done. banking.statement.import, checked on every request.
 */
#[Layout('ui::layouts.school')]
class Import extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** The lines the preview shows. */
    public const int PREVIEW_LINES = 50;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['opening' => 'openingAmount', 'bank_account' => 'account'];

    /** The bank account's details row id (`?account=` preselects it). */
    #[Url]
    public string $account = '';

    public ?TemporaryUploadedFile $file = null;

    public string $openingAmount = '';

    public string $openingSign = 'credit';

    public string $closingAmount = '';

    public string $closingSign = 'credit';

    /** Whether the page shows the preview of what is on the form now. */
    #[Locked]
    public bool $checked = false;

    public function boot(): void
    {
        $this->requirePermission(BankingPermission::STATEMENT);
    }

    public function updated(string $name): void
    {
        $this->checked = false;
    }

    public function check(): void
    {
        $this->checked = false;
        $this->checked = $this->handleFieldErrors(function (): bool {
            [$account, $file] = $this->chosen();
            app(ImportStatement::class)->preview($account, $file, $this->balances($account));

            return true;
        }, fields: self::FIELDS) === true;
    }

    public function importStatement(): void
    {
        $done = $this->handleFieldErrors(function (): BankStatement|BankStatementImport {
            [$account, $file] = $this->chosen();

            return app(ImportStatement::class)->handle($account, $file, $this->balances($account));
        }, fields: self::FIELDS);

        if ($done !== null) {
            // Stored now (FileStore): Livewire's temporary copy of the bank's data goes.
            $this->file?->delete();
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

    /**
     * The typed balances, when the account's format reads none from the file and both are typed.
     *
     * @return array{opening: Money, opening_sign: BalanceSign, closing: Money, closing_sign: BalanceSign}|null
     */
    private function balances(BankAccount $account): ?array
    {
        if (self::readsBalances($account)) {
            return null;
        }
        $opening = $this->moneyOrNull('openingAmount');
        $closing = $this->moneyOrNull('closingAmount');
        if ($opening === null || $closing === null) {
            return null;
        }

        return [
            'opening' => $opening, 'opening_sign' => BalanceSign::tryFrom($this->openingSign) ?? BalanceSign::Credit,
            'closing' => $closing, 'closing_sign' => BalanceSign::tryFrom($this->closingSign) ?? BalanceSign::Credit,
        ];
    }

    /** Whether the account's format reads the balances from the file itself. */
    private static function readsBalances(BankAccount $account): bool
    {
        return is_array($account->parser_options['opening'] ?? null);
    }

    /** @var array<string, string>|null the live banks, read once a request */
    private ?array $banks = null;

    /** @return array<string, string> */
    private function banks(): array
    {
        return $this->banks ??= app(BankingAccounts::class)->banks();
    }

    /**
     * The preview of what is on the form now, or null when it cannot be made (the page then shows Check again).
     *
     * @return array<string, mixed>|null
     */
    private function preview(): ?array
    {
        if (! $this->checked) {
            return null;
        }

        try {
            [$account, $file] = $this->chosen();
            $preview = app(ImportStatement::class)->preview($account, $file, $this->balances($account));
        } catch (FieldError) {
            return null;
        }
        $statement = $preview['statement'];
        $balance = fn (?Money $amount, ?BalanceSign $sign): string => $amount === null || $sign === null ? '' : (string) __('banking.balance.shown', ['amount' => $amount->format(), 'sign' => __($sign->labelKey())]);

        return [
            'period' => ReportDates::rangeText($statement->from, $statement->to, 'banking.statement.period'),
            'opening' => $balance($statement->opening, $statement->openingSign),
            'closing' => $balance($statement->closing, $statement->closingSign),
            'agrees' => $preview['agrees'],
            'new' => $preview['new'],
            'known' => $preview['known'],
            'gap' => $preview['gap'] === null ? null : ReportDates::rangeText($preview['gap']['from'], $preview['gap']['to'], 'banking.statement.period'),
            'beforeSwitchOver' => $preview['before_switch_over'],
            'count' => count($statement->lines),
            'rows' => array_map(Format::row(...), array_slice($statement->lines, 0, self::PREVIEW_LINES)),
        ];
    }

    public function render(): View
    {
        $accounts = BankAccount::query()->whereIn('ledger_account_id', array_keys($this->banks()))->orderBy('bank_name')->orderBy('id')->get();
        $options = [];
        foreach ($accounts as $row) {
            $options[$row->id] = $this->banks()[$row->ledger_account_id];
        }
        $chosen = $accounts->firstWhere('id', $this->account);

        return view('banking::livewire.statements.import', [
            'accounts' => $options,
            'needsBalances' => $chosen instanceof BankAccount && ! self::readsBalances($chosen),
            'noFormat' => $chosen instanceof BankAccount && $chosen->parser_options === [],
            'formatUrl' => $chosen instanceof BankAccount && $this->may(BankingPermission::ACCOUNT)
                ? route('banking.accounts.format', ['school' => app(CurrentSchool::class)->require(), 'account' => $chosen->id]) : null,
            'signs' => [BalanceSign::Credit->value => (string) __(BalanceSign::Credit->labelKey()), BalanceSign::Overdrawn->value => (string) __(BalanceSign::Overdrawn->labelKey())],
            'preview' => $this->preview(),
            'columns' => Format::lineColumns(),
            'backUrl' => route('banking.statements', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('banking.statement.import_title'));
    }
}
