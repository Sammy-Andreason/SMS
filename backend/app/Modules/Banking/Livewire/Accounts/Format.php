<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Accounts;

use App\Modules\Banking\Actions\SaveStatementFormat;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Parsers\MappedFormat;
use App\Modules\Banking\Parsers\MappedParser;
use App\Modules\Banking\Parsers\StatementRefused;
use App\Modules\Banking\Support\BankingAccounts;
use App\Modules\Banking\Support\StatementLineTable;
use App\Platform\Files\FileStore;
use App\Platform\Http\FieldError;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * `/banking/accounts/{account}/format` (design 7.2 "Bank accounts"; plan F2, D44): how this bank's statement file is
 * read, the generic reader's column map (Parsers\MappedFormat), held as one `$map` (`map.date`, `map.money_in`, ...;
 * the balance cells as `opening_row` and `opening_col`): the header row, the column names of the date, what it says,
 * the reference, money in and money out or one signed amount, the running balance, the date format, the opening and
 * closing balance cells, Cr and Dr, and a CSV file's separator; saved through SaveStatementFormat. Once the account
 * has statements it warns that changing which columns are read can make lines already imported look new. "Try it on a
 * file" reads a statement with the map as it stands, unsaved, and shows its first lines or why it cannot; it stores
 * nothing and keeps nothing it read on the page. banking.account.manage, checked on every request.
 */
#[Layout('ui::layouts.school')]
class Format extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** The methods this screen writes or reads a file through (ScreenPermissionsTest walks them). */
    public const array SUBMITS = ['save', 'tryFile'];

    /** The lines a try shows. */
    public const int TRY_LINES = 10;

    /** The map's fields, as the form holds them, with their defaults. */
    private const array FIELDS = [
        'header_row' => '1', 'date' => '', 'date_format' => 'd/m/Y', 'description' => '', 'reference' => '', 'money_in' => '',
        'money_out' => '', 'amount' => '', 'balance' => '', 'opening_row' => '', 'opening_col' => '', 'closing_row' => '',
        'closing_col' => '', 'cr_dr' => false, 'delimiter' => ',',
    ];

    #[Locked]
    public string $recordId = '';

    #[Locked]
    public string $ledgerName = '';

    /** @var array<string, string|bool> the map as typed: FIELDS' keys */
    public array $map = self::FIELDS;

    /** A statement to try the map on; never stored. */
    public ?TemporaryUploadedFile $file = null;

    /** Whether the page shows the try of $file. */
    #[Locked]
    public bool $trying = false;

    public function boot(): void
    {
        $this->requirePermission(BankingPermission::ACCOUNT);
    }

    public function mount(BankAccount $account): void
    {
        $this->ledgerName = app(BankingAccounts::class)->banks()[$account->ledger_account_id] ?? abort(404);
        $this->recordId = $account->id;
        $saved = $account->parser_options;
        foreach (self::FIELDS as $key => $default) {
            $value = $saved[$key] ?? null;
            $this->map[$key] = is_bool($default) ? $value === true : (is_scalar($value) ? (string) $value : $default);
        }
        foreach (['opening', 'closing'] as $which) {
            $cell = $saved[$which] ?? null;
            $this->map[$which.'_row'] = is_array($cell) && is_scalar($cell['row'] ?? null) ? (string) $cell['row'] : '';
            $this->map[$which.'_col'] = is_array($cell) && is_scalar($cell['col'] ?? null) ? (string) $cell['col'] : '';
        }
    }

    public function updated(string $name): void
    {
        $this->trying = false;
    }

    public function save(): void
    {
        $account = BankAccount::query()->findOrFail($this->recordId);
        $saved = $this->handleFieldErrors(fn (): BankAccount => app(SaveStatementFormat::class)->handle($account, MappedParser::KEY, $this->options()), fields: self::errorFields());

        if ($saved !== null) {
            $this->finishSave(__('banking.format.saved', ['name' => $this->ledgerName]), 'banking.accounts');
        }
    }

    public function tryFile(): void
    {
        $this->trying = false;
        if ($this->file === null) {
            $this->resetErrorBag();
            $this->addError('file', __('banking.statement.file_required'));

            return;
        }
        $this->trying = $this->handleFieldErrors(function (): bool {
            MappedFormat::from($this->options());

            return true;
        }, fields: self::errorFields()) === true;
    }

    /**
     * An Action's field as the map's field on this form.
     *
     * @return array<string, string>
     */
    private static function errorFields(): array
    {
        $fields = ['opening' => 'map.opening_row', 'closing' => 'map.closing_row', 'parser_key' => 'formError'];
        foreach (array_keys(self::FIELDS) as $key) {
            $fields[$key] ??= 'map.'.$key;
        }

        return $fields;
    }

    /**
     * The map as the Action takes it.
     *
     * @return array<string, mixed>
     */
    private function options(): array
    {
        $text = fn (string $key): string => is_string($this->map[$key] ?? null) ? $this->map[$key] : '';
        $cell = fn (string $which): ?array => trim($text($which.'_row')) === '' && trim($text($which.'_col')) === ''
            ? null : ['row' => $text($which.'_row'), 'col' => $text($which.'_col')];
        $options = [];
        foreach (['header_row', 'date', 'date_format', 'description', 'reference', 'money_in', 'money_out', 'amount', 'balance', 'delimiter'] as $key) {
            $options[$key] = $text($key);
        }

        return [...$options, 'opening' => $cell('opening'), 'closing' => $cell('closing'), 'cr_dr' => ($this->map['cr_dr'] ?? false) === true];
    }

    /**
     * The try's first lines and balances, or why the file cannot be read; nothing when not trying.
     *
     * @return array{refused: string|null, rows: list<array<string, mixed>>, count: int, opening: string|null, closing: string|null}|null
     */
    private function tried(): ?array
    {
        if (! $this->trying || $this->file === null) {
            return null;
        }

        try {
            $mime = app(FileStore::class)->sheetType($this->file);
            $statement = app(MappedParser::class)->parse($this->file->getRealPath() ?: $this->file->getPathname(), $mime, $this->options());
        } catch (StatementRefused|FieldError $refused) {
            return ['refused' => $refused->message(), 'rows' => [], 'count' => 0, 'opening' => null, 'closing' => null];
        }
        $balances = $statement->balances;

        return [
            'refused' => null,
            'rows' => array_map(fn ($line): array => StatementLineTable::read($line), array_slice($statement->lines, 0, self::TRY_LINES)),
            'count' => count($statement->lines),
            'opening' => $balances === null ? null : $balances->openingSign->shown($balances->opening),
            'closing' => $balances === null ? null : $balances->closingSign->shown($balances->closing),
        ];
    }

    public function render(): View
    {
        $formats = [];
        foreach (MappedFormat::DATE_FORMATS as $format) {
            // How the bank writes 31 January 2026, then that day as the app writes it (live test M13).
            $formats[$format] = (string) __('banking.format.date_example', ['example' => MappedParser::example($format), 'day' => ReportDates::dayText(CarbonImmutable::parse(MappedParser::EXAMPLE_DAY))]);
        }

        return view('banking::livewire.accounts.format', [
            'backUrl' => route('banking.accounts.edit', ['school' => app(CurrentSchool::class)->require(), 'account' => $this->recordId]),
            'dateFormats' => $formats,
            'delimiters' => [',' => (string) __('banking.format.delimiter.comma'), ';' => (string) __('banking.format.delimiter.semicolon'), "\t" => (string) __('banking.format.delimiter.tab')],
            'hasStatements' => BankStatement::query()->where('bank_account_id', $this->recordId)->exists(),
            'tried' => $this->tried(),
            'columns' => StatementLineTable::columns(),
        ])->title(__('banking.format.title', ['name' => $this->ledgerName]));
    }
}
