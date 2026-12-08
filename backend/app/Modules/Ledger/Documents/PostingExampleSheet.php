<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Documents;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PostingExample;
use App\Modules\Ledger\Contracts\PostingExampleSheets;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Ui\Table\Column;

/** PostingExampleSheets: the Ledger's sheet of worked posting examples (view `ledger::pdf.posting-examples`). */
final readonly class PostingExampleSheet implements PostingExampleSheets
{
    public const string VIEW = 'ledger::pdf.posting-examples';

    public function __construct(private PdfRenderer $renderer, private ChartAccounts $chart) {}

    public function render(string $title, string $intro, string $signOff, array $examples, string $printedBy): string
    {
        return $this->renderer->render(self::VIEW, $this->contents($title, $intro, $signOff, $examples, $printedBy));
    }

    public function contents(string $title, string $intro, string $signOff, array $examples, string $printedBy): array
    {
        $ids = [];
        foreach ($examples as $example) {
            foreach ($example->request->lines as $line) {
                $ids[] = $this->accountId($line) ?? '';
            }
        }
        $names = $this->chart->labels(array_values(array_unique(array_filter($ids))));

        return [
            'title' => $title,
            'intro' => $intro,
            'signOff' => $signOff,
            'printedBy' => $printedBy,
            'examples' => array_map(fn (PostingExample $example): array => [
                'code' => $example->code,
                'title' => $example->title,
                'explanation' => $example->explanation,
                'on' => $example->request->entryDate->translatedFormat(Column::DATE_FORMAT),
                'description' => $example->request->description,
                'source' => "{$example->request->sourceType}, {$example->request->sourceEvent}",
                'opening' => $example->request->kind === PostingKind::Opening,
                'lines' => array_map(fn (PostingLine $line): array => [
                    'account' => $names[$this->accountId($line) ?? ''] ?? $line->account->value,
                    'party' => $line->party === null ? '' : $example->party,
                    'debit' => $line->side === Side::Debit ? $line->amount->format() : '',
                    'credit' => $line->side === Side::Credit ? $line->amount->format() : '',
                ], $example->request->lines),
            ], $examples),
        ];
    }

    /** The account a line is posted to: its id, or the one its mapping points at (null when none). */
    private function accountId(PostingLine $line): ?string
    {
        return $line->account->isMapping ? $this->chart->idForMapping($line->account->value) : $line->account->value;
    }
}
