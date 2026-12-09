<?php

declare(strict_types=1);

namespace App\Platform\Ui;

/** What a form does after its document was matched to the bank line it was opened from (Contracts\BankLineMatch). */
final readonly class BankLineMatched
{
    /**
     * @param  string  $status  what the person is told, in words
     * @param  string  $route  the named route opened next (in the current school)
     * @param  array<string, string>  $parameters  its parameters, not the school
     */
    public function __construct(public string $status, public string $route, public array $parameters = []) {}
}
