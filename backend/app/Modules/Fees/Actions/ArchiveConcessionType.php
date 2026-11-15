<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeConcessionType;

/** Archives a concession type (never deletes it): SaveConcessionType's `archived` flag. */
final readonly class ArchiveConcessionType
{
    public function __construct(private SaveConcessionType $save) {}

    public function handle(FeeConcessionType $type, ?string $reason = null): FeeConcessionType
    {
        return $this->save->handle(['archived' => true], $type, $reason);
    }
}
