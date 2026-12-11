<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Closure;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * An action on one row of a kit table. It always names the permission it needs, and its handler calls a module
 * Action (a component never writes models itself). There is no built-in delete: archive actions use
 * tone('danger').
 */
final class RowAction
{
    private ?string $permission = null;

    private ?string $confirmKey = null;

    private bool $needsReason = false;

    private string $reasonWords = 'ui.confirm.reason';

    private string $tone = 'default';

    private ?Closure $visible = null;

    private ?Closure $offered = null;

    private ?Closure $handler = null;

    private ?Closure $warning = null;

    private ?string $doneKey = null;

    private function __construct(public readonly string $key, public readonly string $labelKey) {}

    public static function make(string $key, string $labelKey): self
    {
        return new self($key, $labelKey);
    }

    /**
     * Archive (danger, confirmed) on a live row and Restore (confirmed) on an archived one, both under $permission:
     * keys `archive` and `restore`, labels and confirm messages `{$keys}.archive`, `.archive_confirm`, `.restore` and
     * `.restore_confirm`. A row is archived while `archived_at` is set; $archivable can hide Archive on a live row
     * (a system record). Each handler is fn (Model $row, ?string $reason), calling a module Action. Each says so once
     * done ("Archived." or "Restored."; live test M9).
     *
     * @return list<self>
     */
    public static function archivePair(string $permission, string $keys, Closure $archive, Closure $restore, ?Closure $archivable = null): array
    {
        return [
            self::make('archive', "{$keys}.archive")->permission($permission)->confirm("{$keys}.archive_confirm")->tone('danger')
                ->visible(fn (Model $row): bool => $row->getAttribute('archived_at') === null && ($archivable === null || $archivable($row) === true))
                ->handle($archive)->done('ui.table.archived'),
            self::make('restore', "{$keys}.restore")->permission($permission)->confirm("{$keys}.restore_confirm")
                ->visible(fn (Model $row): bool => $row->getAttribute('archived_at') !== null)
                ->handle($restore)->done('ui.table.restored'),
        ];
    }

    public function permission(string $permission): self
    {
        $this->permission = $permission;

        return $this;
    }

    /**
     * Ask before running. With $reason, the person must also give a reason of at least
     * WithDataTable::minReason() characters, passed to the handler.
     */
    public function confirm(string $messageKey, bool $reason = false): self
    {
        $this->confirmKey = $messageKey;
        $this->needsReason = $reason;

        return $this;
    }

    /**
     * The words of the reason box, for an action whose "reason" is better called something else (a note of what was
     * done): the translation keys `{$prefix}_label`, `_hint`, `_required` (with :min) and `_too_long` (with :max).
     * The kit's own are `ui.confirm.reason_*`.
     */
    public function reasonWords(string $prefix): self
    {
        $this->reasonWords = $prefix;

        return $this;
    }

    /** @param  'default'|'danger'  $tone */
    public function tone(string $tone): self
    {
        $this->tone = $tone;

        return $this;
    }

    /**
     * Whether the action applies to a row (it is hidden and refused where it does not): a closure taking the
     * table's own model, e.g. fn (Student $row): bool.
     */
    public function visible(Closure $visible): self
    {
        $this->visible = $visible;

        return $this;
    }

    /**
     * Whether the action is offered (shown) on a row it applies to: a closure taking the table's own model. Unlike
     * visible(), a click where it is no longer offered still runs, so a screen opened before the row changed gets the
     * Action's own refusal in words, not a 403 (approving a budget once another was approved for its year).
     */
    public function offeredWhen(Closure $offered): self
    {
        $this->offered = $offered;

        return $this;
    }

    /**
     * An extra warning in the confirm dialog for some rows: fn (Staff $row): ?string, returning the translated
     * text or null for none (archiving your own record, say). It only informs; the Action still decides.
     */
    public function warning(Closure $warning): self
    {
        $this->warning = $warning;

        return $this;
    }

    /** What the action does: fn (Student $row, ?string $reason): void, calling a module Action. */
    public function handle(Closure $handler): self
    {
        $this->handler = $handler;

        return $this;
    }

    /** What the table says once the action went through (`Approved.`; live test M9): a translation key. */
    public function done(string $messageKey): self
    {
        $this->doneKey = $messageKey;

        return $this;
    }

    /** The key of what the table says once the action went through, or null to say nothing. */
    public function doneKey(): ?string
    {
        return $this->doneKey;
    }

    public function requiredPermission(): string
    {
        return $this->permission ?? throw new LogicException("Row action [{$this->key}] declares no permission.");
    }

    public function confirmKey(): ?string
    {
        return $this->confirmKey;
    }

    public function needsReason(): bool
    {
        return $this->needsReason;
    }

    /** The reason box's translation key for $part (`label`, `hint`, `required`, `too_long`). */
    public function reasonKey(string $part): string
    {
        return "{$this->reasonWords}_{$part}";
    }

    public function isDanger(): bool
    {
        return $this->tone === 'danger';
    }

    public function appliesTo(Model $row): bool
    {
        return $this->visible === null || ($this->visible)($row) === true;
    }

    /** Whether the action is shown on $row: it applies there and is offered there. */
    public function isOfferedOn(Model $row): bool
    {
        return $this->appliesTo($row) && ($this->offered === null || ($this->offered)($row) === true);
    }

    public function warningFor(Model $row): ?string
    {
        $warning = $this->warning === null ? null : ($this->warning)($row);

        return is_string($warning) && $warning !== '' ? $warning : null;
    }

    public function run(Model $row, ?string $reason): void
    {
        $handler = $this->handler ?? throw new LogicException("Row action [{$this->key}] has no handler.");

        $handler($row, $reason);
    }
}
