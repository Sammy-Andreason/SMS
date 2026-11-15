<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\FixturePosting;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A money document of the fixture module, never stored: a charge to a student (Fees receivable against Tuition) or
 * a payment from one (cash against Fees receivable), as Fees' will be. Its id is the journal's source id.
 */
final readonly class FixtureDocument
{
    public const string SOURCE_TYPE = 'fixture.document';

    public function __construct(
        public string $id,
        public bool $isPayment,
        public string $studentId,
        public Money $amount,
        public CarbonImmutable $date,
        public string $cashAccountId,
    ) {}

    /** What the document adds to what the student owes: a charge adds its amount, a payment takes it off. */
    public function owedChange(): int
    {
        return $this->isPayment ? -$this->amount->chhetrum : $this->amount->chhetrum;
    }
}
