<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Queries\ClaimQueue;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Contracts\HomeCard;

/** The accountant's home card of the payment proof queue (F6): how many claims wait, linking to the queue. */
final readonly class ClaimsHomeCard implements HomeCard
{
    public function __construct(private CurrentSchool $school) {}

    public function title(): string
    {
        // The (string) casts here are for the type alone: each key is a line of lang/en.json, so __() gives a string.
        return (string) __('fees.claims.home.title'); // @pest-mutate-ignore: RemoveStringCast
    }

    public function permission(): string
    {
        return FeesPermission::CLAIM_VERIFY;
    }

    public function items(AccessContext $access): array
    {
        return [[
            'label' => (string) __('fees.claims.home.waiting'), // @pest-mutate-ignore: RemoveStringCast
            'count' => ClaimQueue::waitingCount(),
            'url' => route('fees.claims', ['school' => $this->school->require()]),
        ]];
    }
}
