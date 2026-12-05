<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Reads the current school's settings (ARCHITECTURE "Plain settings"). A school's saved values are loaded in one
 * query and remembered per school for the request (scoped); a write to school_settings forgets them. Writes go
 * through SaveSetting.
 */
final class Settings implements RequestMemo
{
    /** @var array<string, array<array-key, mixed>> school id => key => saved value */
    private array $values = [];

    public function __construct(private readonly SettingDefinitions $definitions, private readonly CurrentSchool $current) {}

    public function definition(string $key): SettingDefinition
    {
        return $this->definitions->get($key);
    }

    /**
     * The saved value, or the default while the key has no row. A saved value not of the setting's type throws: a
     * money limit must never quietly fall back to its default. (Its rules are not re-run: they gate writes.) Null
     * only for a nullable setting not set yet, or cleared.
     */
    public function get(string $key): mixed
    {
        return $this->valueOf($this->definition($key));
    }

    public function int(string $key): int
    {
        return $this->intOrNull($key) ?? throw self::notSet($key);
    }

    /** A nullable int setting: null while it is not set. */
    public function intOrNull(string $key): ?int
    {
        $value = $this->read($key, SettingType::Int);

        return $value === null || is_int($value) ? $value : throw self::notType($key);
    }

    public function bool(string $key): bool
    {
        $value = $this->read($key, SettingType::Bool);

        return is_bool($value) ? $value : throw self::notType($key);
    }

    public function string(string $key): string
    {
        $value = $this->read($key, SettingType::String);

        return is_string($value) ? $value : throw self::notType($key);
    }

    public function date(string $key): CarbonImmutable
    {
        return $this->dateOrNull($key) ?? throw self::notSet($key);
    }

    /** A nullable date setting: null while it is not set. */
    public function dateOrNull(string $key): ?CarbonImmutable
    {
        $value = $this->read($key, SettingType::Date);

        return match (true) {
            $value === null => null,
            is_string($value) => CarbonImmutable::parse($value),
            default => throw self::notType($key),
        };
    }

    /** Stored as chhetrum (an int), read as Money. */
    public function money(string $key): Money
    {
        return $this->moneyOrNull($key) ?? throw self::notSet($key);
    }

    /** A nullable money setting: null while it is not set. */
    public function moneyOrNull(string $key): ?Money
    {
        $value = $this->read($key, SettingType::Money);

        return match (true) {
            $value === null => null,
            is_int($value) => Money::chhetrum($value),
            default => throw self::notType($key),
        };
    }

    /**
     * @return list<string>
     */
    public function list(string $key): array
    {
        $value = $this->read($key, SettingType::List);

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : throw self::notType($key);
    }

    /**
     * Reads $key's stored value again (or its absence) into the memo and returns these settings, for a typed read
     * that must see what is committed now: `fresh('fees.start_month')->dateOrNull('fees.start_month')`, under a lock
     * another writer of the key also takes. Every other key keeps its remembered value.
     */
    public function fresh(string $key): self
    {
        $school = $this->current->require();
        $this->definition($key);
        $this->values[$school->id] ??= SchoolSetting::query()->pluck('value', 'key')->all();

        $row = SchoolSetting::query()->where('key', $key)->first(['key', 'value']);
        if ($row === null) {
            unset($this->values[$school->id][$key]);
        } else {
            $this->values[$school->id][$key] = $row->value;
        }

        return $this;
    }

    /**
     * Holds the current school's setting writes until the transaction ends (a transaction-scoped advisory lock;
     * SaveSetting takes the same one): no setting of the school changes under the caller. An Action that reads a
     * limit it must not race takes it first, then reads the limit with fresh() (SubmitBill, plan E2a lock order step
     * 1). Throws Platform\Database\NotInTransaction outside a transaction, where the lock would end with the statement.
     */
    public function lockWrites(): void
    {
        Transactions::requireTransaction('Settings::lockWrites()');
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::writeLockKey($this->current->require()->id)]);
    }

    /** The advisory lock key of school $schoolId's setting writes (lockWrites(), SaveSetting). */
    public static function writeLockKey(string $schoolId): string
    {
        return 'school_settings:'.$schoolId;
    }

    /**
     * The user who last saved $key in the current school, from its audit trail (SaveSetting writes every change
     * through the audited model), or null while nobody has (it reads its default) or the last change had no signed-in
     * user (the console). Plan M9: a bill's maker who last changed the approval limit gets no automatic approval.
     * Read under lockWrites() to see the last change committed.
     */
    public function lastChangedBy(string $key): ?string
    {
        $this->definition($key);
        $setting = SchoolSetting::query()->where('key', $key)->value('id');
        if (! is_string($setting)) {
            return null;
        }
        $actor = AuditEvent::query()->where('subject_type', (new SchoolSetting)->getMorphClass())->where('subject_id', $setting)
            ->orderByDesc('occurred_at')->orderByDesc('id')->value('actor_user_id');

        return is_string($actor) ? $actor : null;
    }

    /** Forgets every remembered value (after any write to school_settings). */
    public function forget(): void
    {
        $this->values = [];
    }

    private function read(string $key, SettingType $type): mixed
    {
        $definition = $this->definition($key);

        if ($definition->type !== $type) {
            throw new LogicException("The setting [{$key}] is a {$definition->type->value}, not a {$type->value}.");
        }

        return $this->valueOf($definition);
    }

    private function valueOf(SettingDefinition $definition): mixed
    {
        $school = $this->current->require();
        $values = $this->values[$school->id] ??= SchoolSetting::query()->pluck('value', 'key')->all();

        if (! array_key_exists($definition->key, $values)) {
            return $definition->defaultFor($school);
        }

        if ($values[$definition->key] === null && $definition->nullable) {
            return null;
        }

        if (! $definition->type->accepts($values[$definition->key])) {
            throw new LogicException("The setting [{$definition->key}] of school [{$school->id}] holds a value that is not a {$definition->type->value}.");
        }

        return $values[$definition->key];
    }

    /** A plain reader met a nullable setting that is not set: the caller wanted the ...OrNull reader. */
    private static function notSet(string $key): LogicException
    {
        return new LogicException("The setting [{$key}] is not set; read it with its ...OrNull reader.");
    }

    /** The value passed valueOf()'s type check, so this cannot happen; PHP's types need the branch. */
    private static function notType(string $key): LogicException
    {
        return new LogicException("The setting [{$key}] did not read as its type.");
    }
}
