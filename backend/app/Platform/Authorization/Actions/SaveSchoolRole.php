<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Actions;

use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\RoleRules;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates a school role (custom: built_in null) or saves one, built-in or custom, with what it may do. Needs
 * school.roles.manage. Keys of $data:
 *  - name: required, trimmed, at most 60 characters, unique in the school whatever its case;
 *  - description: trimmed, at most 200 characters; blank or null means none; an absent key leaves it as it is;
 *  - held: optional, the role's granted keys as the caller read them (the Roles form sends them); when they no longer
 *    match the role's under the lock, the save is refused as changed (settings.roles.changed) and nothing is written;
 *  - permissions: the ticks, a list of keys RoleRules::offered() offers on the role. Anything else (a key not offered,
 *    so school.roles.manage on any role but the built-in school admin, a derived key, a parent's, an unknown one, or
 *    no list at all) is refused before anything is written.
 * Stored: RoleRules::normalise() of the ticks, so the school admin keeps its locked ticks whatever is sent. A newly
 * granted key gets a row (or its false row set true); a key no longer granted has its row set false, never deleted;
 * and every offered tick left off (a together set, all its members) is stored false where it has no row (ruling R29),
 * so what the form showed is what is stored and the sync, which grants a tick only where there is no row, never ticks it.
 * The audit summary names only what the role gained or lost (a new false row changes no access). Every row write is audited by the model, the role's name and description
 * too, and the change as a whole once, as `platform.school_role.permissions_changed`.
 *
 * An existing role's row is locked first (FOR NO KEY UPDATE: a staff save giving the role is not held up), so two
 * saves of one role run one after the other and each reads the rows the other left; the ticks are judged on the role as
 * stored then. A role another school owns, or one deleted a moment before, is refused as gone.
 */
final readonly class SaveSchoolRole
{
    public const string AUDIT_ACTION = 'platform.school_role.permissions_changed';

    public const int NAME_MAX = 60;

    public const int DESCRIPTION_MAX = 200;

    public function __construct(private RoleRules $rules, private AuditWriter $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?SchoolRole $role = null): SchoolRole
    {
        AccessContext::require(PermissionRegistry::ROLES_MANAGE);

        $role ??= new SchoolRole;
        $attributes = ['name' => FieldInput::requiredText($data['name'] ?? null, new FieldError('name', 'settings.roles.name_required'), self::NAME_MAX)];
        if (array_key_exists('description', $data) || ! $role->exists) {
            $attributes['description'] = FieldInput::text($data['description'] ?? null, new FieldError('description', 'settings.roles.description_invalid'), self::DESCRIPTION_MAX);
        }
        $ticks = self::tickList($data['permissions'] ?? null);
        $read = array_key_exists('held', $data) ? self::heldList($data['held']) : null;

        try {
            return DB::transaction(fn (): SchoolRole => $this->save($role, $attributes, $ticks, $read));
        } catch (UniqueConstraintViolationException $e) {
            // Two saves checked the name at the same moment and the other one won. The transaction has rolled back;
            // answer as the check would have.
            if (Violation::is($e, 'school_roles_name_unique')) {
                throw new FieldError('name', 'settings.roles.name_taken');
            }

            throw $e;
        }
    }

    /**
     * @param  array{name: string, description?: string|null}  $attributes
     * @param  list<mixed>  $ticks
     * @param  list<string>|null  $read  the grants the caller read the role with, or null to compare nothing
     */
    private function save(SchoolRole $role, array $attributes, array $ticks, ?array $read): SchoolRole
    {
        $stored = $role->exists
            ? SchoolRole::query()->whereKey($role->getKey())->lock('for no key update')->first() ?? throw new FieldError('role', 'settings.roles.gone')
            : $role;
        $ticks = $this->offeredTicks($stored, $ticks);

        $taken = SchoolRole::query()
            ->whereRaw('lower(name) = lower(?)', [$attributes['name']])
            ->when($stored->exists, fn ($query) => $query->whereKeyNot($stored->getKey()))
            ->exists();
        if ($taken) {
            throw new FieldError('name', 'settings.roles.name_taken');
        }

        $stored->fill($attributes)->save();

        // Read after the lock: the rows another save of this role left, not what the caller loaded.
        /** @var array<string, SchoolRolePermission> $rows */
        $rows = $stored->permissions()->get()->keyBy('permission')->all();
        $held = array_keys(array_filter($rows, fn (SchoolRolePermission $row): bool => $row->granted));
        if ($read !== null && array_diff($held, $read) + array_diff($read, $held) !== []) {
            // Changed since the caller read it (another admin, or a deploy's sync): saving would undo that unseen.
            throw new FieldError('permissions', 'settings.roles.changed');
        }
        $granted = $this->rules->normalise($stored, $ticks);

        $added = array_values(array_diff($granted, $held));
        $removed = array_values(array_diff($held, $granted));
        sort($removed);

        foreach ($added as $permission) {
            if (isset($rows[$permission])) {
                $rows[$permission]->update(['granted' => true]);
            } else {
                $stored->permissions()->create(['permission' => $permission, 'granted' => true]);
            }
        }

        foreach ($removed as $permission) {
            $rows[$permission]->update(['granted' => false]);
        }

        // Every offered tick left off is a decision too (ruling R29): stored false where there is no row yet, so a
        // later release that makes it a default, or a sync run after this save, never ticks it.
        foreach (array_diff($this->rules->tickPermissions($stored), $granted) as $permission) {
            if (! isset($rows[$permission])) {
                $stored->permissions()->create(['permission' => $permission, 'granted' => false]);
            }
        }

        if ($added !== [] || $removed !== []) {
            $this->audit->record(self::AUDIT_ACTION, $stored, after: ['added' => $added, 'removed' => $removed]);
        }

        if ($stored !== $role) {
            $role->setRawAttributes($stored->getAttributes(), sync: true);
        }

        return $role;
    }

    /**
     * The grants the caller read the role with, as a list of keys: anything else is refused as a change.
     *
     * @return list<string>
     */
    private static function heldList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new FieldError('permissions', 'settings.roles.changed');
        }

        $keys = [];
        foreach ($value as $key) {
            $keys[] = is_string($key) ? $key : throw new FieldError('permissions', 'settings.roles.changed');
        }

        return $keys;
    }

    /**
     * The ticks sent, as a list: anything else is refused before the transaction, never read as "untick everything".
     *
     * @return list<mixed>
     */
    private static function tickList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new FieldError('permissions', 'settings.roles.permission_invalid');
        }

        return $value;
    }

    /**
     * The ticks, each a key offered on $role as stored (read under the lock), before anything is written.
     *
     * @param  list<mixed>  $value
     * @return list<string>
     */
    private function offeredTicks(SchoolRole $role, array $value): array
    {
        $offered = array_flip($this->rules->offeredKeys($role));

        $ticks = [];
        foreach ($value as $key) {
            if (! is_string($key) || ! isset($offered[$key])) {
                throw new FieldError('permissions', 'settings.roles.permission_invalid');
            }
            $ticks[$key] = $key;
        }

        return array_values($ticks);
    }
}
