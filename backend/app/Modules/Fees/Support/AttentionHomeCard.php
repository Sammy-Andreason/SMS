<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Contracts\HomeCard;

/**
 * The accountant's home card (design 6.2; C11 carry, C12): how many rows each Needs attention tab lists
 * (NeedsAttention::counts()), each linking to its tab. For whoever works the list (fees.charge.adjust).
 */
final readonly class AttentionHomeCard implements HomeCard
{
    public function __construct(private CurrentSchool $school) {}

    public function title(): string
    {
        return (string) __('fees.attention.home.title');
    }

    public function permission(): string
    {
        return FeesPermission::CHARGE_ADJUST;
    }

    public function items(AccessContext $access): array
    {
        $school = $this->school->require();
        $items = [];
        foreach (NeedsAttention::counts() as $kind => $count) {
            $about = NeedsAttention::KINDS[$kind];
            $items[] = ['label' => (string) __($about['home']), 'count' => $count, 'url' => route($about['route'], ['school' => $school])];
        }

        return $items;
    }
}
