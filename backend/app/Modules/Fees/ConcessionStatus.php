<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Where a concession stands (design 3.5, 6.3): `draft` (not yet sent; no screen makes one now: proposing submits),
 * `submitted` (waiting for the principal), `approved` (applied to each new charge of its head in its months),
 * `rejected`, and `ended` (approved, then stopped from a month: its `to_month`). Only an approved or ended concession
 * applies, and only to charges made after its approval (D13).
 */
enum ConcessionStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Ended = 'ended';
}
