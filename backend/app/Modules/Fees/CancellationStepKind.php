<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * One step of cancelling a charge (design 4.4), in the order they are taken: release an allocation to advance (P9),
 * reverse a concession adjustment (the reverse of P3), reverse a plan discount in force (the reverse of P23, pilot plan
 * F2.3: a cancellation ends the offer, R31, so it is never written again), cancel the gross (P4), write a concession
 * again for the part kept (P3), and put released money back on the charge up to what it still owes (P8).
 */
enum CancellationStepKind: string
{
    case Release = 'release';
    case ReverseConcession = 'reverse_concession';
    case ReverseDiscount = 'reverse_discount';
    case Cancel = 'cancel';
    case Concede = 'concede';
    case PutBack = 'put_back';
}
