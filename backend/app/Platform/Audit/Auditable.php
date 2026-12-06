<?php

declare(strict_types=1);

namespace App\Platform\Audit;

use App\Platform\Database\Transactions;
use Illuminate\Database\Eloquent\Model;

/**
 * Required on every Master and Config model (AuditCoverageTest). Writes, through AuditWriter and in the same
 * database transaction as the change:
 *
 *  - `{morph}.created`  after = the new row (created_at and updated_at left out);
 *  - `{morph}.updated`  before/after = only the attributes that changed, never updated_at; a save that changes
 *    nothing else writes no row;
 *  - `{morph}.archived` instead of `.updated` (never both) when archived_at goes from null to set, or status
 *    changes to one of auditArchivedStatuses(); before/after still carry the whole diff;
 *  - `{morph}.restored` instead of `.updated` when archived_at goes from set back to null (owner decision O17);
 *  - `{morph}.{verb}` instead of `.updated` when status changes to a value auditStatusVerbs() names (a period's
 *    `closed`, its `open` as `reopened`), when the change is not an archive or a restore;
 *  - `{morph}.deleted`  before = the row, for hard deletes (e.g. a role taken off a staff member).
 *
 * `{morph}` is the model's morph-map alias (requireMorphMap makes a class name impossible). Every attribute cast as
 * encrypted (`encrypted`, `encrypted:array`, ..., and the AsEncrypted* cast classes: EncryptedCasts), those named by auditRedact(), and always cid, cid_encrypted and
 * cid_hash, are written as "[redacted]". Every other value is
 * written as the model serialises it (auditValues), the same on the before side and the after side.
 *
 * save() and delete() run inside a transaction (a savepoint when one is already open), so a change whose audit
 * row cannot be written is rolled back. Only model events are audited: query-builder updates and deletes
 * bypass them, so code that changes audited rows must go through the models.
 *
 * @phpstan-require-extends Model
 */
trait Auditable
{
    private const string REDACTED = '[redacted]';

    /** @var list<string> always redacted, whatever the model says */
    private const array ALWAYS_REDACTED = ['cid', 'cid_encrypted', 'cid_hash'];

    /** The reason for this instance's next save or delete (withAuditReason), written on its audit event. */
    private ?string $auditReason = null;

    public static function bootAuditable(): void
    {
        static::created(function (Model $model): void {
            /** @var self $model */
            $model->auditWrite('created', null, $model->auditValues($model->auditWithoutTimestamps($model->getAttributes())));
        });

        static::updated(function (Model $model): void {
            /** @var self $model */
            $changes = $model->auditWithoutTimestamps($model->getChanges());

            if ($changes === []) {
                return;
            }

            $before = [];
            foreach (array_keys($changes) as $key) {
                $before[$key] = $model->getRawOriginal($key);
            }

            $model->auditWrite(
                match (true) {
                    $model->auditIsArchive($before, $changes) => 'archived',
                    $model->auditIsRestore($before, $changes) => 'restored',
                    default => $model->auditStatusVerb($changes) ?? 'updated',
                },
                $model->auditValues($before),
                $model->auditValues($changes),
            );
        });

        static::deleted(function (Model $model): void {
            /** @var self $model */
            $model->auditWrite('deleted', $model->auditValues($model->auditWithoutTimestamps($model->getAttributes())), null);
        });
    }

    /**
     * @param  array{touch?: bool|null}  $options
     */
    public function save(array $options = []): bool
    {
        try {
            // The write and its audit row together; inside Transactions::flat the caller's savepoint does that.
            return Transactions::run(fn (): bool => parent::save($options));
        } finally {
            $this->auditReason = null;
        }
    }

    public function delete(): ?bool
    {
        try {
            return Transactions::run(fn (): ?bool => parent::delete());
        } finally {
            $this->auditReason = null;
        }
    }

    /**
     * Gives the next save() or delete() of this instance a reason, written in the `reason` column of the audit
     * event that write produces (an archive's, say), and of no other event. Cleared once that write is done,
     * whether or not it changed anything. Blank means none.
     */
    public function withAuditReason(?string $reason): static
    {
        $this->auditReason = AuditReason::normalise($reason);

        return $this;
    }

    /**
     * Extra attributes to redact besides cid, cid_encrypted, cid_hash and every encrypted cast.
     *
     * @return list<string>
     */
    protected function auditRedact(): array
    {
        return [];
    }

    /**
     * The status values that mean archived (a student's 'left'). archived_at needs no declaring.
     *
     * @return list<string>
     */
    protected function auditArchivedStatuses(): array
    {
        return [];
    }

    /**
     * Status values that name their own event, value => verb (a period's ['closed' => 'closed', 'open' =>
     * 'reopened']). None by default.
     *
     * @return array<string, string>
     */
    protected function auditStatusVerbs(): array
    {
        return [];
    }

    /**
     * The verb auditStatusVerbs() gives the status this save moved to, or null.
     *
     * @param  array<string, mixed>  $changes
     */
    private function auditStatusVerb(array $changes): ?string
    {
        $status = $changes['status'] ?? null;

        return is_string($status) ? ($this->auditStatusVerbs()[$status] ?? null) : null;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function auditWrite(string $verb, ?array $before, ?array $after): void
    {
        app(AuditWriter::class)->record($this->getMorphClass().'.'.$verb, $this, $before, $after, $this->auditReason);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function auditWithoutTimestamps(array $attributes): array
    {
        foreach ([$this->getUpdatedAtColumn(), $this->getCreatedAtColumn()] as $column) {
            if ($column !== null) {
                unset($attributes[$column]);
            }
        }

        return $attributes;
    }

    /**
     * Raw attribute values as they are written to the log: redacted where the model says so, and every other
     * value passed through the model's casts and serialised as the model serialises itself (dates as ISO 8601
     * in UTC, enums as their value). `before` (raw from the database) and `after` (as just set) both come
     * through here, so the same value always reads the same in the log.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function auditValues(array $attributes): array
    {
        // Every attribute cast as encrypted (any `encrypted:*`, and the AsEncrypted* cast classes too) is redacted
        // whatever the model says (E1 review M1, phase E review m5).
        $encrypted = array_keys(array_filter($this->getCasts(), EncryptedCasts::is(...)));
        $redacted = array_intersect([...self::ALWAYS_REDACTED, ...$encrypted, ...$this->auditRedact()], array_keys($attributes));
        $plain = array_diff_key($attributes, array_flip($redacted));

        // A bare instance of the same model: its casts and date format, none of this record's state.
        $serialised = $this->newInstance()->setRawAttributes($plain)->makeVisible(array_keys($plain))->setAppends([])->attributesToArray();

        $values = [];
        foreach (array_keys($attributes) as $key) {
            // Redaction never goes through a cast: an `encrypted` cast would decrypt the value first.
            $values[$key] = in_array($key, $redacted, true) ? self::REDACTED : ($serialised[$key] ?? null);
        }

        return $values;
    }

    /**
     * archived_at cleared. (A status leaving auditArchivedStatuses() stays `.updated`: a student's return is the
     * re-admission Action's own event.)
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $changes
     */
    private function auditIsRestore(array $before, array $changes): bool
    {
        return array_key_exists('archived_at', $changes) && $before['archived_at'] !== null && $changes['archived_at'] === null;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $changes
     */
    private function auditIsArchive(array $before, array $changes): bool
    {
        if (array_key_exists('archived_at', $changes) && $before['archived_at'] === null && $changes['archived_at'] !== null) {
            return true;
        }

        $archived = $this->auditArchivedStatuses();

        return array_key_exists('status', $changes)
            && in_array($changes['status'], $archived, true)
            && ! in_array($before['status'], $archived, true);
    }
}
