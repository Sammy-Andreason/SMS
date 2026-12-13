<?php

declare(strict_types=1);

namespace App\Platform\Http\Idempotency;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Thrown inside Idempotent's transaction to roll a 5xx's key and work back; caught there, and its response sent. */
final class ServerErrorRolledBack extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('A 5xx answer: the idempotency key and the work are rolled back.');
    }
}
