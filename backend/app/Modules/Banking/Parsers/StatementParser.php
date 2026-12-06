<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

/**
 * One bank statement format (design 3.10 "Parsers", D44, T13): reads a stored statement file into its lines. The first
 * is the generic MappedParser (a column map the accountant saves per bank account); a reader per bank follows when
 * sample statements arrive. A parser refuses in words (StatementRefused, with the row) anything it cannot read; it
 * never guesses, and never half-reads a file.
 */
interface StatementParser
{
    /** The key a bank account's `parser_key` names it by (ParserRegistry). */
    public function key(): string;

    /**
     * The statement in the file at $path, whose type as sniffed from its bytes is $mime, read with the account's
     * saved $options.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws StatementRefused
     */
    public function parse(string $path, string $mime, array $options): ParsedStatement;
}
