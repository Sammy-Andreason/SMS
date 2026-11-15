<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeConcessionType;

/** Brings an archived concession type back (O17): SaveConcessionType's `archived` flag. */
final readonly class RestoreConcessionType
{
    public function __construct(private SaveConcessionType $save) {}

    public function handle(FeeConcessionType $type, ?string $reason = null): FeeConcessionType
    {
        return $this->save->handle(['archived' => false], $type, $reason);
    }
}
