<?php

declare(strict_types=1);

namespace App\Platform\Database;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Walks the Postgres catalogue and reports every schema convention a table breaks
 * (ARCHITECTURE 10.2). Run by the schema conventions guard-rail test, so a migration
 * that forgets a convention fails without anyone writing a test for it.
 *
 * Every message starts with "check N:" so a test can tell which check fired.
 */
final class SchemaInspector
{
    /** Tables Laravel owns. They keep their keys, so check 10 (uuid id) skips them. */
    public const array FRAMEWORK_TABLES = [
        'jobs',
        'job_batches',
        'failed_jobs',
        'cache',
        'cache_locks',
        'sessions',
        'migrations',
        'personal_access_tokens',
    ];

    /** Contact lookups are the one place an index may lead with something other than school_id (Task 6). */
    public const array CONTACT_INDEX_TABLES = ['staff', 'guardians', 'students'];

    public const array CONTACT_INDEX_COLUMNS = ['email', 'phone'];

    /** Log tables nothing may reference by foreign key (check 8): the three named in ARCHITECTURE 9, and the notification log. A prefix such as platform_ or fixture_ still matches. */
    private const string LOG_TABLE_PATTERN = '/(^|_)(notifications|notification_deliveries|audit_events|attendance_mark_events)$/';

    /** The role the application connects as: it owns nothing and gets the grants each table allows. */
    public const string APP_ROLE = 'sms_app';

    private const string DEFINER_ROLE = 'sms_definer';

    /** Schemas Postgres owns. Everything else must be `public` (databaseViolations). */
    private const string SYSTEM_SCHEMAS = "n.nspname not in ('pg_catalog', 'information_schema') and n.nspname not like 'pg\\_toast%' and n.nspname not like 'pg\\_temp%'";

    /**
     * @param  list<string>|null  $onlyTables  inspect exactly these tables; null inspects every table
     *                                         except the `fixture_*` test tables
     * @return array<string, list<string>> table => violation messages (empty when clean)
     */
    public static function violations(?array $onlyTables = null): array
    {
        $tables = $onlyTables ?? array_values(array_filter(
            self::tableNames(),
            fn (string $table): bool => ! str_starts_with($table, 'fixture_'),
        ));

        $found = [];
        $report = function (string $table, string $message) use (&$found): void {
            $found[$table][] = $message;
        };

        $columns = self::columns();
        $indexes = self::indexes();
        $foreignKeys = self::foreignKeys();
        $checks = self::checkConstraints();

        foreach ($tables as $table) {
            $tenant = ! in_array($table, GlobalTables::ALL, true);

            if ($tenant) {
                self::checkTenantShape($table, $columns[$table] ?? [], $indexes[$table] ?? [], $report);
                self::checkIndexesLeadWithSchool($table, $indexes[$table] ?? [], $foreignKeys[$table] ?? [], $report);
                self::checkGrants($table, $report);
            }

            self::checkColumnTypes($table, $columns[$table] ?? [], $checks[$table] ?? [], $report);
            self::checkUuidKey($table, $columns[$table] ?? [], $report);
            self::checkForeignKeys($table, $foreignKeys[$table] ?? [], $indexes[$table] ?? [], $report);
            self::checkEnumChecks($table, $columns[$table] ?? [], $report);
        }

        ksort($found);

        return $found;
    }

    /**
     * Checks on the database as a whole, which the per-table checks cannot see because they read tables of the
     * current schema only:
     *  - no materialised view (it carries no row-level security);
     *  - no table, view or sequence outside the `public` schema (the per-table checks never look there);
     *  - sms_definer owns nothing but the allow-listed SECURITY DEFINER functions: a view or table it owned
     *    would read every school through the definer_lookup policies.
     *
     * @param  bool  $includeFixtures  also report the `fixture_*` canaries (the real assertion leaves them out)
     * @return list<string>
     */
    public static function databaseViolations(bool $includeFixtures = false): array
    {
        $problems = [];
        $fixture = fn (string ...$names): bool => ! $includeFixtures
            && array_any($names, fn (string $name): bool => str_starts_with($name, 'fixture_'));

        foreach (self::rows(
            "select n.nspname as schema, c.relname as name, c.relkind::text as kind, pg_get_userbyid(c.relowner) as owner
             from pg_class c join pg_namespace n on n.oid = c.relnamespace
             where c.relkind in ('r', 'p', 'v', 'm', 'f', 'S') and ".self::SYSTEM_SCHEMAS.'
             order by n.nspname, c.relname'
        ) as $row) {
            $schema = self::text($row, 'schema');
            $name = self::text($row, 'name');

            if ($fixture($schema, $name)) {
                continue;
            }

            if (self::text($row, 'kind') === 'm') {
                $problems[] = "materialised view [{$schema}.{$name}]: materialised views carry no row-level security";
            }

            if ($schema !== 'public') {
                $problems[] = "[{$schema}.{$name}] is outside the public schema, where no convention is checked";
            }

            if (self::text($row, 'owner') === self::DEFINER_ROLE) {
                $problems[] = "[{$schema}.{$name}] is owned by ".self::DEFINER_ROLE.', which may own only the allow-listed functions';
            }
        }

        foreach (self::rows(
            'select n.nspname as schema, p.proname as name from pg_proc p join pg_namespace n on n.oid = p.pronamespace
             where pg_get_userbyid(p.proowner) = ? order by n.nspname, p.proname',
            [self::DEFINER_ROLE],
        ) as $row) {
            $schema = self::text($row, 'schema');
            $name = self::text($row, 'name');

            if (! $fixture($name) && ($schema !== 'public' || ! in_array($name, DefinerFunctions::ALLOWED, true))) {
                $problems[] = "function [{$schema}.{$name}] is owned by ".self::DEFINER_ROLE.' but is not on DefinerFunctions::ALLOWED';
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    public static function tableNames(): array
    {
        $names = [];

        foreach (self::rows(
            "select c.relname as name from pg_class c join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema() and c.relkind in ('r', 'p') order by c.relname"
        ) as $row) {
            $names[] = self::text($row, 'name');
        }

        return $names;
    }

    /**
     * Check 1 (tenant shape: school_id, forced RLS, policies, unique(school_id, id)).
     *
     * @param  array<string, array{type: string, notnull: bool, comment: string}>  $columns
     * @param  list<array{name: string, primary: bool, unique: bool, partial: bool, keys: list<string>}>  $indexes
     * @param  callable(string, string): void  $report
     */
    private static function checkTenantShape(string $table, array $columns, array $indexes, callable $report): void
    {
        $schoolId = $columns['school_id'] ?? null;

        if ($schoolId === null || $schoolId['type'] !== 'uuid' || ! $schoolId['notnull']) {
            $report($table, 'check 1: needs school_id uuid NOT NULL');
        }

        $rls = self::rows(
            'select c.relrowsecurity as enabled, c.relforcerowsecurity as forced from pg_class c
             join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relname = ?',
            [$table],
        )[0] ?? [];

        if (($rls['enabled'] ?? false) !== true) {
            $report($table, 'check 1: row level security is not enabled');
        }

        if (($rls['forced'] ?? false) !== true) {
            $report($table, 'check 1: row level security is not forced');
        }

        $hasIsolation = false;

        foreach (self::rows(
            'select policyname as name, permissive, roles::text as roles, cmd, qual, with_check
             from pg_policies where schemaname = current_schema() and tablename = ?',
            [$table],
        ) as $policy) {
            $name = self::text($policy, 'name');

            if ($name === 'tenant_isolation') {
                $hasIsolation = true;

                $exact = self::text($policy, 'cmd') === 'ALL'
                    && self::text($policy, 'permissive') === 'PERMISSIVE'
                    && self::text($policy, 'roles') === '{public}'
                    && self::isTenantPredicate(self::text($policy, 'qual'))
                    && self::isTenantPredicate(self::text($policy, 'with_check'));

                if (! $exact) {
                    // The stored text is printed so a deparse difference on a new Postgres major can be read off CI.
                    $report($table, 'check 1: tenant_isolation must be PERMISSIVE FOR ALL TO public with the exact school_id USING and WITH CHECK expression'
                        .' (found '.self::text($policy, 'permissive').' FOR '.self::text($policy, 'cmd').' TO '.self::text($policy, 'roles')
                        .' USING '.self::text($policy, 'qual').' WITH CHECK '.self::text($policy, 'with_check').')');
                }

                continue;
            }

            if ($name !== 'definer_lookup') {
                $report($table, "check 1: unexpected policy [{$name}]; only tenant_isolation and definer_lookup are allowed");

                continue;
            }

            if (! in_array($table, DefinerFunctions::LOOKUP_TABLES, true)) {
                $report($table, 'check 1: definer_lookup policy on a table outside DefinerFunctions::LOOKUP_TABLES');
            }

            $wellFormed = self::text($policy, 'cmd') === 'SELECT'
                && self::text($policy, 'roles') === '{sms_definer}'
                && self::text($policy, 'permissive') === 'PERMISSIVE'
                && self::text($policy, 'qual') === 'true'
                && ($policy['with_check'] ?? null) === null;

            if (! $wellFormed) {
                $report($table, 'check 1: definer_lookup must be PERMISSIVE FOR SELECT TO sms_definer USING (true)');
            }
        }

        if (! $hasIsolation) {
            $report($table, 'check 1: missing the tenant_isolation policy');
        }

        $hasUnique = false;

        foreach ($indexes as $index) {
            if ($index['unique'] && ! $index['partial'] && $index['keys'] === ['school_id', 'id']) {
                $hasUnique = true;
            }
        }

        if (! $hasUnique) {
            $report($table, 'check 1: missing unique(school_id, id)');
        }
    }

    /**
     * Whether a policy expression, as Postgres prints it (pg_policies.qual / with_check), is the tenant
     * predicate of BlueprintMacros::TENANT_PREDICATE. Postgres stores a parsed tree and prints it back in its own
     * words, which differ from what was written and may differ between major versions, so both sides are
     * normalised before they are compared.
     */
    public static function isTenantPredicate(string $printed): bool
    {
        return $printed !== '' && self::normalisePredicate($printed) === self::normalisePredicate(BlueprintMacros::TENANT_PREDICATE);
    }

    /**
     * Drops only what carries no meaning in this one expression: letter case, whitespace, the `::text` casts
     * Postgres adds to string literals, the column alias it gives the sub-select, and parentheses. Every token
     * that decides who may see a row (the column, the operator, the setting name, the `true` that tolerates a
     * missing setting, the empty string, the uuid cast) stays, so a weaker predicate cannot come out equal.
     */
    private static function normalisePredicate(string $expression): string
    {
        $text = strtolower($expression);
        $text = (string) preg_replace('/\s+as\s+"?nullif"?/', '', $text);
        $text = str_replace('::text', '', $text);

        return (string) preg_replace('/[\s()]+/', '', $text);
    }

    /**
     * Check 5. Exceptions: the contact indexes, and an index leading with a foreign key into a global table
     * (e.g. school_logins.user_id): check 6 needs that index, and it cannot lead with school_id.
     *
     * @param  list<array{name: string, primary: bool, unique: bool, partial: bool, keys: list<string>}>  $indexes
     * @param  list<array{name: string, columns: list<string>, target: string, targetColumns: list<string>, onDelete: string}>  $foreignKeys
     * @param  callable(string, string): void  $report
     */
    private static function checkIndexesLeadWithSchool(string $table, array $indexes, array $foreignKeys, callable $report): void
    {
        $globalForeignKeyColumns = [];

        foreach ($foreignKeys as $foreignKey) {
            if (count($foreignKey['columns']) === 1 && in_array($foreignKey['target'], GlobalTables::ALL, true)) {
                $globalForeignKeyColumns[] = $foreignKey['columns'][0];
            }
        }

        foreach ($indexes as $index) {
            $leading = $index['keys'][0] ?? null;

            if ($index['primary'] || $leading === 'school_id' || in_array($leading, $globalForeignKeyColumns, true)) {
                continue;
            }

            $contact = in_array($table, self::CONTACT_INDEX_TABLES, true)
                && count($index['keys']) === 1
                && in_array($leading, self::CONTACT_INDEX_COLUMNS, true);

            if (! $contact) {
                $report($table, "check 5: index [{$index['name']}] does not lead with school_id");
            }
        }
    }

    /**
     * Check 9.
     *
     * @param  callable(string, string): void  $report
     */
    private static function checkGrants(string $table, callable $report): void
    {
        foreach (['SELECT', 'INSERT'] as $privilege) {
            $granted = self::rows(
                'select has_table_privilege(?, to_regclass(quote_ident(current_schema()) || \'.\' || quote_ident(?)), ?) as ok',
                [self::APP_ROLE, $table, $privilege],
            )[0]['ok'] ?? false;

            if ($granted !== true) {
                $report($table, 'check 9: '.self::APP_ROLE." lacks {$privilege}");
            }
        }
    }

    /**
     * Insert-only tables made before insertOnly() existed: their migrations revoke the grants by hand and have run.
     * They have no {table}_insert_only trigger, so the table owner could still change them (the audit purge of race
     * tests relies on that). Every new insert-only table uses the macro; files has it since its follow-up migration.
     */
    public const array LEGACY_INSERT_ONLY = ['audit_events'];

    /**
     * What lets rows of a Fact table change (ARCHITECTURE 3.4): a DELETE or TRUNCATE grant for the app role; an
     * UPDATE grant with no enabled {table}_freeze trigger behind it (freezeRows); or, with no UPDATE grant, no
     * enabled {table}_insert_only trigger (insertOnly), which refuses the owner too; or a money column its freeze
     * lists as changeable, or a freeze that records no lists at all (so nothing shows its money is fixed). Empty when the table is insert-only or a voidable fact. The Fact tables guard rail runs it
     * over every Fact model.
     *
     * @return list<string>
     */
    public static function factTableProblems(string $table): array
    {
        $insertOnly = $table.BlueprintMacros::INSERT_ONLY_SUFFIX;
        $freeze = $table.BlueprintMacros::FREEZE_SUFFIX;
        $row = self::rows(
            "select has_table_privilege(?, c.oid, 'UPDATE') as may_update, has_table_privilege(?, c.oid, 'DELETE') as may_delete,
                has_table_privilege(?, c.oid, 'TRUNCATE') as may_truncate,
                exists (select 1 from pg_trigger t where t.tgrelid = c.oid and t.tgname = ? and t.tgenabled <> 'D') as frozen,
                exists (select 1 from pg_trigger t where t.tgrelid = c.oid and t.tgname = ? and t.tgenabled <> 'D') as insert_only
             from pg_class c where c.oid = to_regclass(quote_ident(current_schema()) || '.' || quote_ident(?))",
            [self::APP_ROLE, self::APP_ROLE, self::APP_ROLE, $freeze, $insertOnly, $table],
        )[0] ?? null;

        if ($row === null) {
            return ["there is no table [{$table}]"];
        }

        $problems = [];
        foreach (['DELETE' => 'may_delete', 'TRUNCATE' => 'may_truncate'] as $privilege => $key) {
            if ($row[$key] === true) {
                $problems[] = self::APP_ROLE." may {$privilege}";
            }
        }
        if ($row['may_update'] === true && $row['frozen'] !== true) {
            $problems[] = self::APP_ROLE." may UPDATE and there is no enabled {$freeze} trigger";
        }
        // A fact's money never changes after it is written: a void or a reversal is how it is undone.
        if ($row['frozen'] === true) {
            $lists = self::triggerLists($table, $freeze);
            if ($lists === null) {
                // Without its lists nothing says the money is not changeable: report it rather than pass it.
                $problems[] = "{$freeze} records no column lists (made by hand, not freezeRows())";
            }
            foreach ($lists['changeable'] ?? [] as $column) {
                if (self::isMoneyColumn($column)) {
                    $problems[] = "money column {$column} is changeable in {$freeze}";
                }
            }
        }
        if ($row['may_update'] !== true && $row['insert_only'] !== true && ! in_array($table, self::LEGACY_INSERT_ONLY, true)) {
            $problems[] = "there is no enabled {$insertOnly} trigger";
        }

        return $problems;
    }

    /**
     * The approvable tables (those with an enabled {table}_decided trigger, BlueprintMacros::approvable), by name.
     * Every Fact table's money is fixed by its freeze (factTableProblems); an approvable document is Master, and
     * what fixes its money once decided is the decision trigger, so approvableMoneyProblems() checks that.
     *
     * @return list<string>
     */
    public static function approvableTables(): array
    {
        $tables = [];
        foreach (self::rows(
            "select c.relname as name from pg_trigger t join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace
              where n.nspname = current_schema() and t.tgname = c.relname || ? and t.tgenabled <> 'D' order by c.relname",
            [BlueprintMacros::DECIDED_SUFFIX],
        ) as $row) {
            $tables[] = self::text($row, 'name');
        }

        return $tables;
    }

    /**
     * The money columns (`amount`, `*_amount`) of an approvable $table that its decision trigger does not freeze
     * (not in its `decides` list): a decided amount that could still change after the principal approved it. Other
     * Master and Config money (a price on a fee schedule, a limit setting) is the school's to edit and is not checked;
     * money that moves is a Fact (factTableProblems) or an approvable document (this).
     *
     * @return list<string>
     */
    public static function approvableMoneyProblems(string $table): array
    {
        $decides = self::triggerLists($table, $table.BlueprintMacros::DECIDED_SUFFIX)['decides'] ?? null;
        if ($decides === null) {
            return ["{$table}_decided records no decides list"];
        }

        $problems = [];
        foreach (self::rows(
            "select a.attname as name from pg_attribute a
              where a.attrelid = to_regclass(quote_ident(current_schema()) || '.' || quote_ident(?)) and a.attnum > 0 and not a.attisdropped
              order by a.attnum",
            [$table],
        ) as $row) {
            $column = self::text($row, 'name');
            if (self::isMoneyColumn($column) && ! in_array($column, $decides, true)) {
                $problems[] = "money column {$column} is not in {$table}_decided's decides list";
            }
        }

        return $problems;
    }

    /**
     * The column lists one of our triggers on $table records in its comment (BlueprintMacros::listsComment):
     * approvable()'s `decides`, freezeRows()'s `changeable` and `settableOnce`. Null when $table has no enabled
     * trigger $trigger, or it records no lists (made before they were recorded).
     *
     * @return array<string, list<string>>|null
     */
    public static function triggerLists(string $table, string $trigger): ?array
    {
        $comment = self::rows(
            "select obj_description(t.oid, 'pg_trigger') as comment from pg_trigger t
              where t.tgrelid = to_regclass(quote_ident(current_schema()) || '.' || quote_ident(?)) and t.tgname = ? and t.tgenabled <> 'D'",
            [$table, $trigger],
        )[0]['comment'] ?? null;
        $lists = is_string($comment) ? json_decode($comment, true) : null;

        if (! is_array($lists)) {
            return null;
        }

        $read = [];
        foreach ($lists as $name => $columns) {
            $read[(string) $name] = is_array($columns) ? array_values(array_filter($columns, is_string(...))) : [];
        }

        return $read;
    }

    /** A money column (ARCHITECTURE 3.2, N8): `amount` or `*_amount`. Its type and sign CHECK are check 4. */
    public static function isMoneyColumn(string $name): bool
    {
        return $name === 'amount' || str_ends_with($name, '_amount');
    }

    /**
     * Checks 3 and 4. A money column must be bigint with the CHECK `{table}_{column}_sign` that it is >= 0 or > 0
     * (what the money() macro writes).
     *
     * @param  array<string, array{type: string, notnull: bool, comment: string}>  $columns
     * @param  array<string, string>  $checks  constraint name => definition
     * @param  callable(string, string): void  $report
     */
    private static function checkColumnTypes(string $table, array $columns, array $checks, callable $report): void
    {
        foreach ($columns as $name => $column) {
            if (preg_match('/^timestamp(\(\d+\))? without time zone$/', $column['type']) === 1) {
                $report($table, "check 3: column [{$name}] is a naive timestamp; use timestampTz");
            }

            if (self::isMoneyColumn($name) && $column['type'] !== 'bigint') {
                $report($table, "check 4: money column [{$name}] is {$column['type']}; it must be bigint");
            }

            $sign = '/^CHECK \(\('.preg_quote($name, '/').' >=? 0\)\)$/';
            if (self::isMoneyColumn($name) && preg_match($sign, $checks["{$table}_{$name}_sign"] ?? '') !== 1) {
                $report($table, "check 4: money column [{$name}] has no {$table}_{$name}_sign CHECK ({$name} >= 0 or > 0)");
            }

            if ($column['type'] === 'real' || $column['type'] === 'double precision') {
                $report($table, "check 4: column [{$name}] is {$column['type']}; floats are banned");
            }
        }
    }

    /**
     * Check 10.
     *
     * @param  array<string, array{type: string, notnull: bool, comment: string}>  $columns
     * @param  callable(string, string): void  $report
     */
    private static function checkUuidKey(string $table, array $columns, callable $report): void
    {
        if (in_array($table, self::FRAMEWORK_TABLES, true)) {
            return;
        }

        if (($columns['id']['type'] ?? null) !== 'uuid') {
            $report($table, 'check 10: needs a uuid id column');
        }
    }

    /**
     * Checks 2, 6, 8 and 11.
     *
     * @param  list<array{name: string, columns: list<string>, target: string, targetColumns: list<string>, onDelete: string}>  $foreignKeys
     * @param  list<array{name: string, primary: bool, unique: bool, partial: bool, keys: list<string>}>  $indexes
     * @param  callable(string, string): void  $report
     */
    private static function checkForeignKeys(string $table, array $foreignKeys, array $indexes, callable $report): void
    {
        foreach ($foreignKeys as $foreignKey) {
            $target = $foreignKey['target'];

            if (! in_array($target, GlobalTables::ALL, true)) {
                $from = array_search('school_id', $foreignKey['columns'], true);
                $to = array_search('school_id', $foreignKey['targetColumns'], true);

                if ($from === false || $to === false) {
                    $report($table, "check 2: foreign key [{$foreignKey['name']}] into tenant table [{$target}] must be composite and include school_id");
                } elseif ($from !== $to) {
                    // (parent_id, school_id) -> (school_id, id) includes school_id on both sides and enforces nothing.
                    $report($table, "check 2: foreign key [{$foreignKey['name']}] into tenant table [{$target}] must pair school_id with school_id");
                }
            }

            // Check 11: 'r' is RESTRICT and 'a' is NO ACTION (the same refusal, checked at the end of the statement).
            // No exceptions today; if one is ever justified, add an allow-list of constraint names here with the reason.
            if (! in_array($foreignKey['onDelete'], ['r', 'a'], true)) {
                $action = ['c' => 'CASCADE', 'n' => 'SET NULL', 'd' => 'SET DEFAULT'][$foreignKey['onDelete']] ?? $foreignKey['onDelete'];
                $report($table, "check 11: foreign key [{$foreignKey['name']}] is ON DELETE {$action}; foreign keys must be RESTRICT");
            }

            if (preg_match(self::LOG_TABLE_PATTERN, $target) === 1) {
                $report($table, "check 8: foreign key [{$foreignKey['name']}] points into the log table [{$target}]");
            }

            $width = count($foreignKey['columns']);
            $wanted = $foreignKey['columns'];
            sort($wanted);
            $supported = false;

            foreach ($indexes as $index) {
                $leading = array_slice($index['keys'], 0, $width);
                sort($leading);

                if (! $index['partial'] && $leading === $wanted) {
                    $supported = true;
                }
            }

            if (! $supported) {
                $report($table, "check 6: foreign key [{$foreignKey['name']}] has no index on (".implode(', ', $foreignKey['columns']).')');
            }
        }
    }

    /**
     * Check 7.
     *
     * @param  array<string, array{type: string, notnull: bool, comment: string}>  $columns
     * @param  callable(string, string): void  $report
     */
    private static function checkEnumChecks(string $table, array $columns, callable $report): void
    {
        foreach ($columns as $name => $column) {
            if (! str_starts_with($column['comment'], 'enum:')) {
                continue;
            }

            $enum = substr($column['comment'], strlen('enum:'));
            $parts = explode('::', $enum, 2);
            $class = $parts[0];
            $method = $parts[1] ?? null;

            if (! enum_exists($class) || ! is_subclass_of($class, BackedEnum::class)) {
                $report($table, "check 7: column [{$name}] names [{$enum}], which is not a backed enum");

                continue;
            }

            try {
                $cases = EnumCases::of($class, $method);
            } catch (InvalidArgumentException $e) {
                $report($table, "check 7: column [{$name}]: {$e->getMessage()}");

                continue;
            }

            $expected = array_map(fn (BackedEnum $case): string => (string) $case->value, $cases);
            sort($expected);
            $matches = false;
            $actualSets = [];

            foreach (self::rows(
                "select pg_get_constraintdef(k.oid) as def from pg_constraint k
                 join pg_class c on c.oid = k.conrelid join pg_namespace n on n.oid = c.relnamespace
                 join pg_attribute a on a.attrelid = c.oid and a.attnum = any (k.conkey)
                 where n.nspname = current_schema() and c.relname = ? and a.attname = ? and k.contype = 'c'",
                [$table, $name],
            ) as $row) {
                preg_match_all("/'((?:[^']|'')*)'::/", self::text($row, 'def'), $found);
                $actual = array_map(fn (string $value): string => str_replace("''", "'", $value), $found[1]);
                sort($actual);
                $actualSets[] = '['.implode(', ', $actual).']';

                if ($actual === $expected) {
                    $matches = true;
                }
            }

            if (! $matches) {
                $report($table, "check 7: CHECK on [{$name}] does not match {$enum} (expected ["
                    .implode(', ', $expected).'], found '.($actualSets === [] ? 'no CHECK' : implode(' ', $actualSets)).')');
            }
        }
    }

    /**
     * @return array<string, array<string, array{type: string, notnull: bool, comment: string}>>
     */
    private static function columns(): array
    {
        $columns = [];

        foreach (self::rows(
            "select c.relname as tbl, a.attname as col, format_type(a.atttypid, a.atttypmod) as type,
                    a.attnotnull as notnull, coalesce(col_description(c.oid, a.attnum), '') as comment
             from pg_class c join pg_namespace n on n.oid = c.relnamespace
             join pg_attribute a on a.attrelid = c.oid
             where n.nspname = current_schema() and c.relkind in ('r', 'p') and a.attnum > 0 and not a.attisdropped
             order by c.relname, a.attnum"
        ) as $row) {
            $columns[self::text($row, 'tbl')][self::text($row, 'col')] = [
                'type' => self::text($row, 'type'),
                'notnull' => ($row['notnull'] ?? false) === true,
                'comment' => self::text($row, 'comment'),
            ];
        }

        return $columns;
    }

    /**
     * The CHECK constraints of each table.
     *
     * @return array<string, array<string, string>> table => constraint name => definition
     */
    private static function checkConstraints(): array
    {
        $checks = [];

        foreach (self::rows(
            "select c.relname as tbl, k.conname as name, pg_get_constraintdef(k.oid) as def
             from pg_constraint k join pg_class c on c.oid = k.conrelid join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema() and k.contype = 'c'"
        ) as $row) {
            $checks[self::text($row, 'tbl')][self::text($row, 'name')] = self::text($row, 'def');
        }

        return $checks;
    }

    /**
     * @return array<string, list<array{name: string, primary: bool, unique: bool, partial: bool, keys: list<string>}>>
     */
    private static function indexes(): array
    {
        $indexes = [];

        // Key columns in order; expression columns show as "<expression>". INCLUDE columns are not keys.
        foreach (self::rows(
            "select t.relname as tbl, ic.relname as name, i.indisprimary as is_primary, i.indisunique as is_unique,
                    i.indpred is not null as partial,
                    (select string_agg(coalesce(a.attname::text, '<expression>'), ',' order by k.ord)
                     from unnest(i.indkey::int2[]) with ordinality as k(attnum, ord)
                     left join pg_attribute a on a.attrelid = i.indrelid and a.attnum = k.attnum
                     where k.ord <= i.indnkeyatts) as keys
             from pg_index i join pg_class ic on ic.oid = i.indexrelid join pg_class t on t.oid = i.indrelid
             join pg_namespace n on n.oid = t.relnamespace
             where n.nspname = current_schema() and t.relkind in ('r', 'p')
             order by t.relname, ic.relname"
        ) as $row) {
            $indexes[self::text($row, 'tbl')][] = [
                'name' => self::text($row, 'name'),
                'primary' => ($row['is_primary'] ?? false) === true,
                'unique' => ($row['is_unique'] ?? false) === true,
                'partial' => ($row['partial'] ?? false) === true,
                'keys' => explode(',', self::text($row, 'keys')),
            ];
        }

        return $indexes;
    }

    /**
     * @return array<string, list<array{name: string, columns: list<string>, target: string, targetColumns: list<string>, onDelete: string}>>
     */
    private static function foreignKeys(): array
    {
        $foreignKeys = [];

        foreach (self::rows(
            "select t.relname as tbl, k.conname as name, r.relname as target, k.confdeltype::text as on_delete,
                    (select string_agg(a.attname::text, ',' order by u.ord)
                     from unnest(k.conkey) with ordinality as u(attnum, ord)
                     join pg_attribute a on a.attrelid = k.conrelid and a.attnum = u.attnum) as cols,
                    (select string_agg(a.attname::text, ',' order by u.ord)
                     from unnest(k.confkey) with ordinality as u(attnum, ord)
                     join pg_attribute a on a.attrelid = k.confrelid and a.attnum = u.attnum) as target_cols
             from pg_constraint k join pg_class t on t.oid = k.conrelid join pg_class r on r.oid = k.confrelid
             join pg_namespace n on n.oid = t.relnamespace
             where n.nspname = current_schema() and k.contype = 'f'
             order by t.relname, k.conname"
        ) as $row) {
            $foreignKeys[self::text($row, 'tbl')][] = [
                'name' => self::text($row, 'name'),
                'columns' => explode(',', self::text($row, 'cols')),
                'target' => self::text($row, 'target'),
                'targetColumns' => explode(',', self::text($row, 'target_cols')),
                'onDelete' => self::text($row, 'on_delete'),
            ];
        }

        return $foreignKeys;
    }

    /**
     * @param  list<mixed>  $bindings
     * @return list<array<string, mixed>>
     */
    private static function rows(string $sql, array $bindings = []): array
    {
        $rows = [];

        foreach (DB::select($sql, $bindings) as $row) {
            $columns = [];

            foreach (is_object($row) ? get_object_vars($row) : [] as $name => $value) {
                $columns[(string) $name] = $value;
            }

            $rows[] = $columns;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}
