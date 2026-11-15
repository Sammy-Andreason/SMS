<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use Carbon\CarbonImmutable;

/**
 * What a module asks the ledger to post (ARCHITECTURE 4.3): one journal for one event of one source document,
 * keyed by (sourceType, sourceId, sourceEvent), such as (`fees.payment`, the payment's id, `recorded`). A recipe in
 * the module's Posting/ folder builds it from the document.
 */
final readonly class PostingRequest
{
    /**
     * @param  list<PostingLine>  $lines
     */
    public function __construct(
        public CarbonImmutable $entryDate,
        public string $description,
        public string $sourceType,
        public string $sourceId,
        public string $sourceEvent,
        public array $lines,
        public PostingKind $kind = PostingKind::Normal,
    ) {}

    /**
     * The fingerprint of what is posted: everything but the description, which is wording and not the books. The
     * same source posted again with the same hash is the same posting (a retry); with another, a conflict. Accounts
     * are hashed as the request names them (a mapping key, or an id), amounts in chhetrum, the date as a day.
     */
    public function payloadHash(): string
    {
        return hash('sha256', (string) json_encode([
            $this->entryDate->toDateString(),
            $this->sourceType,
            $this->sourceId,
            $this->sourceEvent,
            $this->kind->value,
            array_map(fn (PostingLine $line): array => [
                $line->account->isMapping,
                $line->account->value,
                $line->side->name,
                $line->amount->chhetrum,
                $line->party?->kind->value,
                $line->party?->id,
                $line->memo,
            ], $this->lines),
        ], JSON_THROW_ON_ERROR));
    }
}
