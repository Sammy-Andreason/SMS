<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Parsers\MappedFormat;
use App\Modules\Banking\Parsers\MappedParser;
use App\Modules\Banking\Parsers\ParserRegistry;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Saves a bank account's statement format (design 3.10, 7.2 "Bank accounts"; plan F2, D44): the reader (`parser_key`,
 * one ParserRegistry knows; `parser_key|banking.format.parser_unknown`) and, for the generic reader, its column map,
 * checked field by field (Parsers\MappedFormat: `<option>|banking.format.*`) and stored in its checked form. Needs
 * banking.account.manage. The bank's details row is taken FOR UPDATE (EnsureBankAccounts::lockOne(), made when
 * missing). Audited by Auditable.
 */
final readonly class SaveStatementFormat
{
    public function __construct(private CurrentSchool $current, private ParserRegistry $parsers, private EnsureBankAccounts $details) {}

    /**
     * @param  array<array-key, mixed>  $options
     */
    public function handle(BankAccount $a, string $parserKey, array $options): BankAccount
    {
        $this->current->require();
        AccessContext::require(BankingPermission::ACCOUNT);
        $this->parsers->get($parserKey);
        $checked = $parserKey === MappedParser::KEY ? MappedFormat::from($options)->options() : throw new FieldError('parser_key', 'banking.format.parser_unknown');

        return Transactions::run(function () use ($a, $parserKey, $checked): BankAccount {
            $locked = $this->details->lockOne($a->ledger_account_id);
            $locked->fill(['parser_key' => $parserKey, 'parser_options' => $checked])->save();
            $a->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
