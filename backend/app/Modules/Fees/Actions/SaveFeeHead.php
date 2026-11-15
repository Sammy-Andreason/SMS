<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Queries\FeeHeadQueries;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Creates or updates a fee head of the current school (design 3.2). Keys of $data (each optional on update):
 *  - code: required, kept in capitals, only letters, digits and hyphens (`fees.head.code_invalid`), unique within
 *    the school (`fees.head.code_taken`), at most MAX_CODE long;
 *  - name: required;
 *  - basis (FeeBasis) and applies_to (FeeAppliesTo): required on create; a system head's are fixed
 *    (`fees.head.system_fixed`), since the module relies on them (the opening balance head is ad hoc for all);
 *  - income_account_id and concession_account_id: required, each a live postable income account of the school
 *    (the concession account is a contra-income one), or `fees.head.income_account_invalid` /
 *    `fees.head.concession_account_invalid`.
 * A new head goes at the end of the list (position), read under the school's head-list lock (FeeHeadQueries). $systemKey is given only by the template's seed
 * (SwitchFeesOn), on create.
 *
 * Both accounts are checked inside this transaction through ChartAccounts::lockPostable, which holds each account's
 * row FOR SHARE (in id order) until the head commits: ArchiveAccount locks the row FOR UPDATE before it asks
 * FeesAccountUsage, so it waits for this save and then sees the account in use, or this waits for the archive and
 * then refuses the account. Auditable writes `fees.head.created` / `.updated`.
 */
final readonly class SaveFeeHead
{
    public const int MAX_CODE = 10;

    public function __construct(private CurrentSchool $current, private ChartAccounts $accounts) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?FeeHead $head = null, ?string $systemKey = null): FeeHead
    {
        $school = $this->current->require();

        $head ??= new FeeHead;
        if ($systemKey !== null && $head->exists) {
            throw new LogicException('A system key is given only to a new head.');
        }

        $creating = ! $head->exists;
        $attributes = [];

        if (array_key_exists('code', $data) || $creating) {
            $required = new FieldError('code', 'fees.head.code_required');
            $attributes['code'] = Str::upper(FieldInput::text($data['code'] ?? null, $required, self::MAX_CODE) ?? throw $required);
            if (preg_match('/^[A-Z0-9-]+$/', $attributes['code']) !== 1) {
                throw new FieldError('code', 'fees.head.code_invalid');
            }
        }

        if (array_key_exists('name', $data) || $creating) {
            $required = new FieldError('name', 'fees.head.name_required');
            $attributes['name'] = FieldInput::text($data['name'] ?? null, $required) ?? throw $required;
        }

        if (array_key_exists('basis', $data) || $creating) {
            $attributes['basis'] = FieldInput::enum($data['basis'] ?? null, FeeBasis::class, new FieldError('basis', 'fees.head.basis_invalid'));
        }

        if (array_key_exists('applies_to', $data) || $creating) {
            $attributes['applies_to'] = FieldInput::enum($data['applies_to'] ?? null, FeeAppliesTo::class, new FieldError('applies_to', 'fees.head.applies_to_invalid'));
        }

        if ($head->system_key !== null) {
            foreach (['basis', 'applies_to'] as $fixed) {
                if (array_key_exists($fixed, $attributes) && $attributes[$fixed] !== $head->{$fixed}) {
                    throw new FieldError($fixed, 'fees.head.system_fixed');
                }
            }
        }

        // Each account to check: field => id given (anything but text is no account).
        $accounts = [];
        foreach (['income_account_id', 'concession_account_id'] as $field) {
            if (array_key_exists($field, $data) || $creating) {
                $accounts[$field] = is_string($data[$field] ?? null) ? $data[$field] : '';
                $attributes[$field] = $accounts[$field];
            }
        }

        if ($creating) {
            $attributes['system_key'] = $systemKey;
        }

        try {
            return Transactions::run(function () use ($school, $head, $attributes, $accounts, $creating): FeeHead {
                $this->lockAccounts($accounts);

                if ($creating) {
                    FeeHeadQueries::lockHeadList($school->id);
                    $last = FeeHead::query()->max('position');
                    $attributes['position'] = (is_int($last) ? $last : 0) + 1;
                }

                $head->fill($attributes)->save();

                return $head;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('code', 'fees.head.code_taken');
        }
    }

    /**
     * Each account held FOR SHARE as a live postable income account, in id order (as the Poster takes its locks), or
     * its field's refusal.
     *
     * @param  array<string, string>  $accounts  field => account id
     */
    private function lockAccounts(array $accounts): void
    {
        asort($accounts);

        foreach ($accounts as $field => $accountId) {
            if (! $this->accounts->lockPostable($accountId, AccountType::Income)) {
                throw $field === 'income_account_id'
                    ? new FieldError('income_account_id', 'fees.head.income_account_invalid')
                    : new FieldError('concession_account_id', 'fees.head.concession_account_invalid');
            }
        }
    }
}
