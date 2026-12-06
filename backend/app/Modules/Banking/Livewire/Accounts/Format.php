<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Accounts;

use App\Modules\Banking\Actions\SaveStatementFormat;
use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Parsers\MappedFormat;
use App\Modules\Banking\Parsers\MappedParser;
use App\Modules\Banking\Parsers\ParsedLine;
use App\Modules\Banking\Parsers\StatementRefused;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Files\FileStore;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * `/banking/accounts/{account}/format` (design 7.2 "Bank accounts"; plan F2, D44): how this bank's statement file is
 * read, the generic reader's column map (Parsers\MappedFormat): the header row, the column names of the date, what it
 * says, the reference, money in and money out or one signed amount, the running balance, the date format, the opening
 * and closing balance cells, Cr and Dr, and a CSV file's separator; saved through SaveStatementFormat. "Try it on a
 * file" reads a statement with the map as it stands on the form, unsaved, and shows its first lines or why it cannot;
 * it stores nothing and keeps nothing it read on the page. banking.account.manage, checked on every request.
 */
#[Layout('ui::layouts.school')]
class Format extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** The lines a try shows. */
    public const int TRY_LINES = 10;

    /** Action fields shown under another name here. */
    private const array FIELDS = [
        'header_row' => 'headerRow', 'date_format' => 'dateFormat', 'money_in' => 'moneyIn', 'money_out' => 'moneyOut',
        'opening' => 'openingRow', 'closing' => 'closingRow', 'cr_dr' => 'crDr', 'parser_key' => 'formError',
    ];

    #[Locked]
    public string $recordId = '';

    #[Locked]
    public string $ledgerName = '';

    public string $headerRow = '1';

    public string $date = '';

    public string $dateFormat = 'd/m/Y';

    public string $description = '';

    public string $reference = '';

    public string $moneyIn = '';

    public string $moneyOut = '';

    public string $amount = '';

    public string $balance = '';

    public string $openingRow = '';

    public string $openingCol = '';

    public string $closingRow = '';

    public string $closingCol = '';

    public bool $crDr = false;

    public string $delimiter = ',';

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
        $options = $account->parser_options;
        $text = fn (string $key, string $default = ''): string => is_scalar($options[$key] ?? null) ? (string) $options[$key] : $default;
        $this->headerRow = $text('header_row', '1');
        foreach (['date' => 'date', 'description' => 'description', 'reference' => 'reference', 'money_in' => 'moneyIn', 'money_out' => 'moneyOut', 'amount' => 'amount', 'balance' => 'balance'] as $key => $property) {
            $this->{$property} = $text($key);
        }
        $this->dateFormat = $text('date_format', 'd/m/Y');
        $this->delimiter = $text('delimiter', ',');
        $this->crDr = ($options['cr_dr'] ?? false) === true;
        foreach (['opening', 'closing'] as $which) {
            $cell = $options[$which] ?? null;
            if (is_array($cell)) {
                $this->{$which.'Row'} = is_scalar($cell['row'] ?? null) ? (string) $cell['row'] : '';
                $this->{$which.'Col'} = is_scalar($cell['col'] ?? null) ? (string) $cell['col'] : '';
            }
        }
    }

    public function updated(string $name): void
    {
        $this->trying = false;
    }

    public function save(): void
    {
        $account = BankAccount::query()->findOrFail($this->recordId);
        $saved = $this->handleFieldErrors(fn (): BankAccount => app(SaveStatementFormat::class)->handle($account, MappedParser::KEY, $this->options()), fields: self::FIELDS);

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
        }, fields: self::FIELDS) === true;
    }

    /**
     * The form as the Action takes it.
     *
     * @return array<string, mixed>
     */
    private function options(): array
    {
        $cell = fn (string $row, string $col): ?array => trim($row) === '' && trim($col) === '' ? null : ['row' => $row, 'col' => $col];

        return [
            'header_row' => $this->headerRow,
            'date' => $this->date,
            'date_format' => $this->dateFormat,
            'description' => $this->description,
            'reference' => $this->reference,
            'money_in' => $this->moneyIn,
            'money_out' => $this->moneyOut,
            'amount' => $this->amount,
            'balance' => $this->balance,
            'opening' => $cell($this->openingRow, $this->openingCol),
            'closing' => $cell($this->closingRow, $this->closingCol),
            'cr_dr' => $this->crDr,
            'delimiter' => $this->delimiter,
        ];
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
        } catch (StatementRefused $refused) {
            return ['refused' => $refused->message(), 'rows' => [], 'count' => 0, 'opening' => null, 'closing' => null];
        } catch (FieldError $refused) {
            return ['refused' => $refused->message(), 'rows' => [], 'count' => 0, 'opening' => null, 'closing' => null];
        }

        $balance = fn (?Money $amount, ?BalanceSign $sign): ?string => $amount === null || $sign === null ? null : (string) __('banking.balance.shown', ['amount' => $amount->format(), 'sign' => __($sign->labelKey())]);

        return [
            'refused' => null,
            'rows' => array_map(self::row(...), array_slice($statement->lines, 0, self::TRY_LINES)),
            'count' => count($statement->lines),
            'opening' => $balance($statement->opening, $statement->openingSign),
            'closing' => $balance($statement->closing, $statement->closingSign),
        ];
    }

    /**
     * A line as the preview tables show it.
     *
     * @return array<string, mixed>
     */
    public static function row(ParsedLine $line): array
    {
        return [
            'date' => ReportDates::dayText($line->date),
            'description' => $line->description,
            'reference' => $line->reference,
            'in' => $line->in->isZero() ? null : $line->in,
            'out' => $line->out->isZero() ? null : $line->out,
            'balance' => $line->balance,
        ];
    }

    /** @return list<Column> */
    public static function lineColumns(): array
    {
        return [
            Column::make('date', 'banking.line.date'),
            Column::make('description', 'banking.line.description'),
            Column::make('reference', 'banking.line.reference'),
            Column::make('in', 'banking.line.in'),
            Column::make('out', 'banking.line.out'),
            Column::make('balance', 'banking.line.balance'),
        ];
    }

    public function render(): View
    {
        $formats = [];
        foreach (MappedFormat::DATE_FORMATS as $format) {
            $formats[$format] = (string) __('banking.format.date_example', ['example' => MappedParser::example($format)]);
        }

        return view('banking::livewire.accounts.format', [
            'backUrl' => route('banking.accounts.edit', ['school' => app(CurrentSchool::class)->require(), 'account' => $this->recordId]),
            'dateFormats' => $formats,
            'delimiters' => [',' => (string) __('banking.format.delimiter.comma'), ';' => (string) __('banking.format.delimiter.semicolon'), "\t" => (string) __('banking.format.delimiter.tab')],
            'tried' => $this->tried(),
            'columns' => self::lineColumns(),
        ])->title(__('banking.format.title', ['name' => $this->ledgerName]));
    }
}
