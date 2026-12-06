<?php

declare(strict_types=1);

namespace App\Platform\Database;

use App\Platform\Http\FieldError;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Idempotent saving by the id the form made (design 5.3): a money form makes its document's id (a UUIDv7) when it
 * opens and holds it `#[Locked]`, so a double click, a retried request or a browser resend arrives with the same id.
 * The Action asks find() under its own locks before it writes: the row saved under the id is returned when it is
 * this submission ($same), and refused as another (the caller's FieldError) when it is not. And when the insert itself
 * breaks the id's key (a resend that committed while this one waited, or an id another school holds), answer()
 * reads again after the rollback. A tenant table's id is unique twice over: its key (`<table>_pkey`) and the
 * `(school_id, id)` unique that tenantForeign() points at (`<table>_school_id_id_unique`), and within one school
 * either may be the one an insert meets first, so both are answered.
 *
 * A money document recorded under a form's id and keeping its submission's `payload_hash` and the void columns
 * (VoidColumns) goes through replayOrRun(), the one rule for all of them (phase E review I4): the same submission is
 * the document it recorded, another submission under the id is refused, and a document since voided is refused with
 * words that say so, never answered as recorded.
 */
final class FormId
{
    /**
     * The form's id for a save: $id when it is a UUID, refused with $invalid (the caller's `form` refusal) when it is
     * not, or a new UUIDv7 when none is sent (a caller with no form, such as a job or the money harness).
     */
    public static function newOrValid(?string $id, FieldError $invalid): string
    {
        if ($id !== null && ! Str::isUuid($id)) {
            throw $invalid;
        }

        return $id ?? (string) Str::uuid7();
    }

    /**
     * The row saved under $id: returned when $same says it is this submission, null when there is none (or RLS hides
     * it: another school's), refused with $changed (the caller's `form` refusal, its key a literal there) when it is
     * another.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  Closure(TModel): bool  $same
     * @return TModel|null
     */
    public static function find(Builder $rows, string $id, Closure $same, FieldError $changed): ?Model
    {
        $existing = $rows->whereKey($id)->first();

        return $existing === null || $same($existing) ? $existing : throw $changed;
    }

    /**
     * Whether $e broke the id key of $table: `<table>_pkey` or `<table>_school_id_id_unique`.
     */
    public static function isIdViolation(QueryException $e, string $table): bool
    {
        return Violation::is($e, "{$table}_pkey", "{$table}_school_id_id_unique");
    }

    /**
     * After a rollback, when $e broke the id key of $rows' table: the row saved under $id now, when it is this
     * submission; another submission is refused with $changed, and an id with no row this school can see (another
     * school's) with $invalid. Null when $e is not about the id: the caller rethrows it.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  Closure(TModel): bool  $same
     * @return TModel|null
     */
    public static function answer(QueryException $e, Builder $rows, string $id, Closure $same, FieldError $changed, FieldError $invalid): ?Model
    {
        if (! self::isIdViolation($e, $rows->getModel()->getTable())) {
            return null;
        }

        return self::find($rows, $id, $same, $changed) ?? throw $invalid;
    }

    /**
     * The document recorded under $id for the submission $hash, or $run's (inside Transactions::run) when there is none:
     * a read before any lock, then the run, and when its insert breaks the id's key (a copy that committed while this
     * one waited, or an id another school holds) a read again after the rollback, an id no row of this school holds
     * being $invalid. A row under the id that is voided is $voided, one with another hash $changed (replayed()). $run
     * asks replayed() again under its own locks, since a copy can commit between the first read and those locks. Any
     * other database error is rethrown for the caller (a reference taken meanwhile).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  Closure(): TModel  $run
     * @return TModel
     */
    public static function replayOrRun(Builder $rows, string $id, string $hash, Closure $run, FieldError $changed, FieldError $invalid, FieldError $voided): Model
    {
        $existing = self::replayed($rows, $id, $hash, $changed, $voided);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return Transactions::run($run);
        } catch (QueryException $e) {
            if (! self::isIdViolation($e, $rows->getModel()->getTable())) {
                throw $e;
            }

            return self::replayed($rows, $id, $hash, $changed, $voided) ?? throw $invalid;
        }
    }

    /**
     * The row saved under $id when it is the submission $hash (its `payload_hash`), null when there is none (or RLS
     * hides it: another school's); refused with $voided when it has been voided (`voided_at` set), with $changed when
     * it holds another submission.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @return TModel|null
     */
    public static function replayed(Builder $rows, string $id, string $hash, FieldError $changed, FieldError $voided): ?Model
    {
        $existing = (clone $rows)->whereKey($id)->first();
        if ($existing === null) {
            return null;
        }
        if ($existing->getAttribute('voided_at') !== null) {
            throw $voided;
        }

        return $existing->getAttribute('payload_hash') === $hash ? $existing : throw $changed;
    }
}
