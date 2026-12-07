<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

/**
 * Where a budget stands (design 3.13, 6.3; D49; plan G3, M8): `draft` (the accountant's work in progress, its lines
 * rewritten freely), `submitted` (waiting for the principal, held as sent), then `approved` or `rejected` by the
 * principal (never one of its makers). An approved budget is frozen; it only gains `superseded_at` when the principal
 * approves a revision in its place. A rejected budget is final, corrected by a copy (CopyBudget).
 */
enum BudgetStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /** Whether its year, name and lines may still change (SaveBudget), and it may be submitted. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** Whether it may be copied to a new draft: a rejected one (to correct it) or an approved one (to revise it). */
    public function isCopyable(): bool
    {
        return $this === self::Rejected || $this === self::Approved;
    }
}
