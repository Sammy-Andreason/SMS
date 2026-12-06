<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use App\Platform\Http\FieldError;

/**
 * The statement formats Banking reads (design 3.10 "Parsers"), by the key a bank account's `parser_key` holds. One so
 * far: `mapped` (MappedParser, the saved column map, D44). A bank's own reader joins this list when its samples arrive.
 */
final readonly class ParserRegistry
{
    /** @var array<string, class-string<StatementParser>> */
    private const array PARSERS = [MappedParser::KEY => MappedParser::class];

    /** The parser $key names; refused (`parser_key|banking.format.parser_unknown`) for a key no parser has. */
    public function get(string $key): StatementParser
    {
        $class = self::PARSERS[$key] ?? throw new FieldError('parser_key', 'banking.format.parser_unknown');

        return app($class);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::PARSERS);
    }
}
