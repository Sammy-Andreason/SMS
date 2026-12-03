<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;

/** The standard school's fee setup, Templates/school_standard.php, read as typed rows. */
final class FeesTemplate
{
    /**
     * @return array{heads: list<array{string, string, FeeBasis, FeeAppliesTo, string, string|null}>, concession_account: string, concession_types: list<string>, concession_head: string, schedule: array{lines: list<array{head: string, class: null, amount: int}>, plan_terms: array<string, string>}, calendar: array{issue_day: int, due_day: int, plans: array<string, array{int, int}>}}
     */
    public static function rows(): array
    {
        /** @var array{heads: list<array{string, string, FeeBasis, FeeAppliesTo, string, string|null}>, concession_account: string, concession_types: list<string>, concession_head: string, schedule: array{lines: list<array{head: string, class: null, amount: int}>, plan_terms: array<string, string>}, calendar: array{issue_day: int, due_day: int, plans: array<string, array{int, int}>}} $template */
        $template = require dirname(__DIR__).'/Templates/school_standard.php';

        return $template;
    }
}
