<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use Illuminate\Database\Eloquent\Model;

/**
 * For the models of records a login can bind to (staff, guardians, students). Whenever one is saved with a
 * change that matters to login (a contact, or whether it is login-eligible), its bindings are reconciled at
 * once, in the same database session, so no Action can forget to call IdentityBinder. A deleted record loses
 * its bindings.
 *
 * Writes that fire no model events (query-builder updates) skip this hook. They still grant nothing: access is
 * worked out from IdentityBinder::liveBindings, which re-checks the record on every request.
 *
 * @phpstan-require-extends Model
 */
trait ReconcilesLogins
{
    /** Columns whose change can add or remove a binding. */
    private const array LOGIN_COLUMNS = ['email', 'phone', 'archived_at', 'login_enabled', 'status'];

    abstract public function loginSubjectKind(): SubjectKind;

    public static function bootReconcilesLogins(): void
    {
        static::saved(function (self $record): void {
            if (! $record->wasRecentlyCreated && ! $record->wasChanged(self::LOGIN_COLUMNS)) {
                return;
            }

            $email = $record->getAttribute('email');
            $phone = $record->getAttribute('phone');

            app(IdentityBinder::class)->contactChanged(
                $record->loginSubjectKind(),
                self::loginRecordId($record),
                null,
                null,
                is_string($email) ? $email : null,
                is_string($phone) ? $phone : null,
            );
        });

        static::deleting(function (self $record): void {
            // Before the delete: the bindings reference the record by foreign key.
            app(IdentityBinder::class)->subjectRemoved($record->loginSubjectKind(), self::loginRecordId($record));
        });
    }

    private static function loginRecordId(Model $record): string
    {
        $id = $record->getKey();

        return is_string($id) ? $id : throw new \LogicException('A login record has no id.');
    }
}
