<?php

declare(strict_types=1);

namespace App\Modules\People;

use Countable;

/**
 * What PromoteYear did, or would do (its preview): the students promoted, each with the next year's section they
 * were placed in, and the students it left where they were, each with the reason. Both are keyed by student id, in
 * the order the year's enrolments were read. Counting it counts the promoted.
 */
final readonly class PromotionResult implements Countable
{
    /**
     * @param  array<string, string>  $promoted  student id => to-section id
     * @param  array<string, PromotionSkip>  $skipped  student id => why
     */
    public function __construct(public array $promoted, public array $skipped) {}

    /**
     * @param  list<PromotionMove>  $moves
     * @param  array<string, PromotionSkip>  $skipped  student id => why
     */
    public static function of(array $moves, array $skipped): self
    {
        $promoted = [];
        foreach ($moves as $move) {
            $promoted[$move->enrolment->student_id] = $move->toSectionId;
        }

        return new self($promoted, $skipped);
    }

    public function count(): int
    {
        return count($this->promoted);
    }
}
