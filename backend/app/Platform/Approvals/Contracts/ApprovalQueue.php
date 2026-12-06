<?php

declare(strict_types=1);

namespace App\Platform\Approvals\Contracts;

/**
 * One kind of document waiting for a decision, as the approvals inbox lists it (plan M5, E5; manifest `approvals`;
 * Approvals\ApprovalQueues): a module declares one per approvable type it owns, and the Platform names no module.
 *
 * A queue also declares `public const array MODELS`: the Approvable models it counts (the guard rail
 * ApprovalQueuesTest holds that every Approvable model belongs to exactly one registered queue).
 */
interface ApprovalQueue
{
    /** "{module}.<name>", unique among the queues. */
    public function key(): string;

    /** The queue's name as the inbox shows it, translated. */
    public function label(): string;

    /** The permission that decides what it counts, one of the module's own. */
    public function permission(): string;

    /**
     * How many wait for the signed-in user's decision: of a type they may decide, never one they made. Asks the module's
     * one definition of "waiting for me, never mine" (the query its own approvals page lists), never restates it.
     */
    public function count(): int;

    /**
     * The NAME of the route of the module's own approvals page, where each document is shown and decided (plan M5). It
     * must be the module's own (its name starts with the module's key and a dot) and carry `can:`, as a source link's
     * route must; otherwise ApprovalQueues leaves the queue out (fails closed).
     */
    public function url(): string;
}
