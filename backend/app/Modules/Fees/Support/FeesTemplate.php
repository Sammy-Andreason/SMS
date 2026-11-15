<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;

/** The standard school's fee setup, Templates/school_standard.php, read as typed rows. */
final class FeesTemplate
{
    /**
     * @return array{heads: list<array{string, string, FeeBasis, FeeAppliesTo, string, string|null}>, concession_account: string, concession_types: list<string>}
     */
    public static function rows(): array
    {
        /** @var array{heads: list<array{string, string, FeeBasis, FeeAppliesTo, string, string|null}>, concession_account: string, concession_types: list<string>} $template */
        $template = require dirname(__DIR__).'/Templates/school_standard.php';

        return $template;
    }
}
