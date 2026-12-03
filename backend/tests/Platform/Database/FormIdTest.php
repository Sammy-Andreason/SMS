<?php

declare(strict_types=1);

use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\FixtureVoucher;
use Tests\Support\ActsInSchool;

/*
 * Platform\Database\FormId (design 5.3): a form's own id makes its save idempotent. The row under the id is this
 * submission (returned), another (refused as changed), or none; after an insert breaks the id's key and rolls back,
 * the same answer is read again, and an id another school holds is refused as invalid. Shown on fixture_vouchers, a
 * tenant table (`fixture_vouchers_pkey` and `fixture_vouchers_school_id_id_unique`).
 */

afterEach(function (): void {
    ActsInSchool::none();
});

/** Whether a voucher is the submission "Lunch, Nu. 500". */
function fiSame(): Closure
{
    return fn (FixtureVoucher $voucher): bool => $voucher->description === 'Lunch' && $voucher->amount->equals(Money::ngultrum(500));
}

/** The QueryException fiInsert() meets; a LogicException when the insert went through. */
function fiBroken(string $id, string $description = 'Lunch', int $ngultrum = 500): QueryException
{
    return fiInsert($id, $description, $ngultrum) ?? throw new LogicException('The insert went through.');
}

/** Inserts a voucher under $id in its own savepoint, as an Action's transaction would; the QueryException it meets. */
function fiInsert(string $id, string $description = 'Lunch', int $ngultrum = 500): ?QueryException
{
    try {
        Transactions::run(function () use ($id, $description, $ngultrum): void {
            $voucher = new FixtureVoucher(['description' => $description, 'amount' => Money::ngultrum($ngultrum)]);
            $voucher->id = $id;
            $voucher->save();
        });

        return null;
    } catch (QueryException $e) {
        return $e;
    }
}

it('finds the submission saved under the id, refuses another, and finds nothing for a new id', function (): void {
    [$school] = twoSchools();
    ActsInSchool::as($school);
    $id = (string) Str::uuid7();
    expect(FormId::find(FixtureVoucher::query(), $id, fiSame(), new FieldError('form', 'ui.form.save')))->toBeNull();

    expect(fiInsert($id))->toBeNull()
        ->and(FormId::find(FixtureVoucher::query(), $id, fiSame(), new FieldError('form', 'ui.form.save'))?->id)->toBe($id)
        ->and(refusedWith(fn () => FormId::find(FixtureVoucher::query(), $id, fn (): bool => false, new FieldError('form', 'ui.form.save'))))->toBe('form|ui.form.save');
});

it('answers a broken id key after the rollback, and retries cleanly', function (): void {
    [$school, $other] = twoSchools();
    ActsInSchool::as($school);
    $id = (string) Str::uuid7();
    fiInsert($id);

    // A resend that met the committed row: rolled back to its savepoint, then the row it met is the answer.
    $resend = fiBroken($id);
    expect(FormId::isIdViolation($resend, 'fixture_vouchers'))->toBeTrue()
        ->and(FormId::answer($resend, FixtureVoucher::query(), $id, fiSame(), new FieldError('form', 'ui.form.save'), new FieldError('form', 'ui.form.save'))?->id)->toBe($id)
        // Another payload under the id is refused as changed.
        ->and(refusedWith(fn () => FormId::answer($resend, FixtureVoucher::query(), $id, fn (): bool => false, new FieldError('form', 'ui.form.save'), new FieldError('form', 'ui.confirm.confirm'))))->toBe('form|ui.form.save')
        // The transaction carries on after the rollback: a new id saves.
        ->and(fiInsert((string) Str::uuid7()))->toBeNull()
        ->and(FixtureVoucher::query()->count())->toBe(2);

    // An id another school holds: the key breaks, and this school sees no row under it.
    $theirs = (string) Str::uuid7();
    inSchool($other, fn () => fiInsert($theirs));
    $taken = fiBroken($theirs);
    expect(refusedWith(fn () => FormId::answer($taken, FixtureVoucher::query(), $theirs, fiSame(), new FieldError('form', 'ui.form.save'), new FieldError('form', 'ui.confirm.confirm'))))->toBe('form|ui.confirm.confirm');

    // Any other violation is not the id's: the caller rethrows it.
    $unrelated = fiBroken((string) Str::uuid7(), ngultrum: 0);
    expect(FormId::isIdViolation($unrelated, 'fixture_vouchers'))->toBeFalse()
        ->and(FormId::answer($unrelated, FixtureVoucher::query(), (string) Str::uuid7(), fiSame(), new FieldError('form', 'ui.form.save'), new FieldError('form', 'ui.form.save')))->toBeNull();
});

it('a tenant table\'s id has the two keys it answers', function (): void {
    $keys = array_column(DB::select("select conname from pg_constraint where conrelid = 'fixture_vouchers'::regclass and contype in ('p', 'u') order by conname"), 'conname');

    expect($keys)->toContain('fixture_vouchers_pkey', 'fixture_vouchers_school_id_id_unique');
});

it('takes a form id that is a UUID, refuses one that is not, and makes one when none is sent', function (): void {
    $invalid = new FieldError('form', 'fees.refund.id_invalid');
    $id = (string) Str::uuid7();

    expect(FormId::newOrValid($id, $invalid))->toBe($id)
        ->and(Str::isUuid(FormId::newOrValid(null, $invalid)))->toBeTrue()
        ->and(FormId::newOrValid(null, $invalid))->not->toBe(FormId::newOrValid(null, $invalid))
        ->and(fn () => FormId::newOrValid('nope', $invalid))->toThrow(fn (FieldError $e) => expect($e)->toBe($invalid));
});
