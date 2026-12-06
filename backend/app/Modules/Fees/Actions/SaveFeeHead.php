<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Queries\FeeHeadQueries;
use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Creates or updates a fee head of the current school (design 3.2). Keys of $data, each required on create:
 *  - code: in capitals, letters, digits and hyphens (`fees.head.code_invalid`), at most MAX_CODE, unique within the
 *    school (`fees.head.code_taken`);
 *  - name;
 *  - basis (FeeBasis) and applies_to (FeeAppliesTo): a system head's are fixed (`fees.head.system_fixed`);
 *  - income_account_id and concession_account_id: each a live postable income account (the concession account is
 *    a contra-income one), or `fees.head.income_account_invalid` / `fees.head.concession_account_invalid`;
 *  - archived (optional): true archives (keeping the first date), false restores (O17); a system head is never
 *    archived (`head`, `fees.head.system`). An archived head is not offered and not generated.
 * A new head goes at the end of the list, its position read under the school's head-list lock (FeeHeadQueries).
 * $systemKey is given only by the template's seed (SwitchFeesOn), on create.
 *
 * Both accounts are re-checked in this transaction through ChartAccounts::lockPostable, which holds each row FOR
 * SHARE (in id order) until the head commits: ArchiveAccount locks the row FOR UPDATE before it asks
 * FeesAccountUsage, so it waits for this save and then sees the account in use, or this waits for the archive and
 * then refuses the account. Auditable writes `fees.head.created`, `.updated`, `.archived` and `.restored`. Needs
 * fees.setup.manage (ArchiveFeeHead and RestoreFeeHead too, through it).
 */
final readonly class SaveFeeHead
{
    public const int MAX_CODE = 10;

    private const array ACCOUNTS = ['income_account_id', 'concession_account_id'];

    public function __construct(private CurrentSchool $current, private ChartAccounts $accounts) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?FeeHead $head = null, ?string $systemKey = null, ?string $reason = null): FeeHead
    {
        $school = $this->current->require();
        // Its own check (phase C review M9): every caller checks too (the screen, SwitchFeesOn's seed).
        AccessContext::require(FeesPermission::SETUP);

        $head ??= new FeeHead;
        if ($systemKey !== null && $head->exists) {
            throw new LogicException('A system key is given only to a new head.');
        }

        $attributes = [];
        foreach (self::fields() as $field => $parse) {
            if (array_key_exists($field, $data) || ! $head->exists) {
                $attributes[$field] = $parse($data[$field] ?? null);
            }
        }

        if ($head->system_key !== null) {
            foreach (['basis', 'applies_to'] as $fixed) {
                if (array_key_exists($fixed, $attributes) && $attributes[$fixed] !== $head->{$fixed}) {
                    throw new FieldError($fixed, 'fees.head.system_fixed');
                }
            }
        }

        if (array_key_exists('archived', $data)) {
            $archived = FieldInput::bool($data['archived'], new FieldError('archived', 'fees.head.archived_invalid'));
            if ($archived && $head->system_key !== null) {
                throw new FieldError('head', 'fees.head.system');
            }
            $attributes['archived_at'] = $archived ? ($head->archived_at ?? now()) : null;
        }

        if (! $head->exists) {
            $attributes['system_key'] = $systemKey;
        }

        try {
            return Transactions::run(function () use ($school, $head, $attributes, $reason): FeeHead {
                $this->lockAccounts(array_intersect_key($attributes, array_flip(self::ACCOUNTS)));

                if (! $head->exists) {
                    FeeHeadQueries::lockHeadList($school->id);
                    $last = FeeHead::query()->max('position');
                    $attributes['position'] = (is_int($last) ? $last : 0) + 1;
                }

                $head->fill($attributes)->withAuditReason($reason)->save();

                return $head;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('code', 'fees.head.code_taken');
        }
    }

    /**
     * Each field of $data and how it is read (anything but text is no account id).
     *
     * @return array<string, Closure(mixed): mixed>
     */
    private static function fields(): array
    {
        return [
            'code' => function (mixed $value): string {
                $code = Str::upper(FieldInput::requiredText($value, new FieldError('code', 'fees.head.code_required'), self::MAX_CODE));

                return preg_match('/^[A-Z0-9-]+$/', $code) === 1 ? $code : throw new FieldError('code', 'fees.head.code_invalid');
            },
            'name' => fn (mixed $value): string => FieldInput::requiredText($value, new FieldError('name', 'fees.head.name_required')),
            'basis' => fn (mixed $value): FeeBasis => FieldInput::enum($value, FeeBasis::class, new FieldError('basis', 'fees.head.basis_invalid')),
            'applies_to' => fn (mixed $value): FeeAppliesTo => FieldInput::enum($value, FeeAppliesTo::class, new FieldError('applies_to', 'fees.head.applies_to_invalid')),
            'income_account_id' => fn (mixed $value): string => is_string($value) ? $value : '',
            'concession_account_id' => fn (mixed $value): string => is_string($value) ? $value : '',
        ];
    }

    /**
     * Each account held FOR SHARE as a live postable income account, in id order (as the Poster takes its locks), or
     * its field's refusal.
     *
     * @param  array<string, mixed>  $accounts  field => account id
     */
    private function lockAccounts(array $accounts): void
    {
        asort($accounts);

        foreach ($accounts as $field => $accountId) {
            if (! is_string($accountId) || ! $this->accounts->lockPostable($accountId, AccountFilter::type(AccountType::Income))) {
                throw $field === 'income_account_id'
                    ? new FieldError('income_account_id', 'fees.head.income_account_invalid')
                    : new FieldError('concession_account_id', 'fees.head.concession_account_invalid');
            }
        }
    }
}
