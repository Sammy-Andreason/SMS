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

    private string $tone = 'default';

    private ?Closure $visible = null;

    private ?Closure $handler = null;

    private ?Closure $warning = null;

    private function __construct(public readonly string $key, public readonly string $labelKey) {}

    public static function make(string $key, string $labelKey): self
    {
        return new self($key, $labelKey);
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

    public function isDanger(): bool
    {
        return $this->tone === 'danger';
    }

    public function appliesTo(Model $row): bool
    {
        return $this->visible === null || ($this->visible)($row) === true;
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
