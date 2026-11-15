<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\FixturePosting\Actions;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Database\Transactions;
use Tests\Fixtures\Modules\FixturePosting\FixtureDocument;

/**
 * Posts a fixture document through the Poster in its own transaction, as a money Action does (the money property
 * harness's post operations). Posting it again returns the same journal.
 */
final readonly class PostFixtureDocument
{
    public function __construct(private Poster $poster, private ChartAccounts $chart) {}

    public function handle(FixtureDocument $document): JournalRef
    {
        $student = new PartyRef(PartyKind::Student, $document->studentId);
        $receivable = AccountRef::mapping('fees.receivable');
        $lines = $document->isPayment
            ? [new PostingLine(AccountRef::id($document->cashAccountId), Side::Debit, $document->amount), new PostingLine($receivable, Side::Credit, $document->amount, $student)]
            : [new PostingLine($receivable, Side::Debit, $document->amount, $student), new PostingLine(AccountRef::id($this->chart->idForSystemKey('fees.income.tuition') ?? ''), Side::Credit, $document->amount)];

        return Transactions::run(fn (): JournalRef => $this->poster->post(new PostingRequest(
            $document->date,
            $document->isPayment ? 'A fixture payment' : 'A fixture charge',
            FixtureDocument::SOURCE_TYPE,
            $document->id,
            'recorded',
            $lines,
        )));
    }
}
