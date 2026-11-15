<?php

declare(strict_types=1);

namespace App\Platform\Database;

use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Identity\Phone;
use BackedEnum;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Fluent;
use InvalidArgumentException;

/**
 * Schema helpers that make a table tenant-safe by construction.
 *
 * Blueprint macros cannot run SQL after the table exists, but they can queue their
 * own commands, which the Postgres grammar compiles (grammar macros named
 * `compile<Command>`). That keeps `$table->tenant()` a single call inside
 * `Schema::create`, so no separate `Schema::createTenant` helper is needed.
 */
final class BlueprintMacros
{
    /**
     * The ARCHITECTURE 2.2 predicate of every tenant_isolation policy (USING and WITH CHECK). SchemaInspector
     * compares each table's stored policy with this, so it is written in one place only.
     */
    public const string TENANT_PREDICATE = "school_id = (select nullif(current_setting('app.school_id', true), '')::uuid)";

    public static function register(): void
    {
        self::registerGrammar();
        self::registerBlueprint();
    }

    /**
     * A macro's column list, each checked to be a name: a migration that passes anything else is a mistake to
     * fail on, not to coerce.
     *
     * @return non-empty-list<string>
     */
    public static function columnNames(mixed $columns): array
    {
        $names = [];

        foreach (is_array($columns) ? $columns : [] as $column) {
            $names[] = is_string($column) && $column !== '' ? $column : throw new InvalidArgumentException('Columns must be column names.');
        }

        return $names === [] ? throw new InvalidArgumentException('At least one column is needed.') : $names;
    }

    private static function registerGrammar(): void
    {
        PostgresGrammar::macro('compileTenantPolicy', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $table = $this->wrapTable($blueprint);
            $isCurrentSchool = BlueprintMacros::TENANT_PREDICATE;

            return [
                "alter table {$table} enable row level security",
                "alter table {$table} force row level security",
                "create policy tenant_isolation on {$table} using ({$isCurrentSchool}) with check ({$isCurrentSchool})",
            ];
        });

        // Contacts are stored normalised (lowercase trimmed email, E.164 Bhutan mobile), so the identity
        // lookups can match with plain equality on an index. The database refuses anything else.
        PostgresGrammar::macro('compileContactChecks', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $table = $this->wrapTable($blueprint);
            $name = fn (string $suffix): string => $this->wrap($blueprint->getTable().'_'.$suffix);

            return [
                // No whitespace anywhere (btrim alone would let a tab, a newline or an inner space through).
                "alter table {$table} add constraint {$name('email_normalised')} check (email is null or (email = lower(email) and email !~ '\\s'))",
                "alter table {$table} add constraint {$name('phone_e164')} check (phone is null or phone ~ '".Phone::STORED_PATTERN."')",
            ];
        });

        PostgresGrammar::macro('compileCheckConstraint', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            return ["alter table {$this->wrapTable($blueprint)} add constraint {$this->wrap($blueprint->getTable().'_'.$command->string('constraint')->toString())} check ({$command->string('expression')->toString()})"];
        });

        PostgresGrammar::macro('compileDropCheckConstraint', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            return ["alter table {$this->wrapTable($blueprint)} drop constraint if exists {$this->wrap($blueprint->getTable().'_'.$command->string('constraint')->toString())}"];
        });

        // One row's date range may not overlap another row's of the same school, or of the same school and $keys
        // (needs the btree_gist extension). A null end is open-ended.
        PostgresGrammar::macro('compileNoOverlappingDates', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $range = "daterange({$this->wrap($command->string('start')->toString())}, {$this->wrap($command->string('end')->toString())}, '[]')";
            $keys = '';
            foreach ((array) $command->get('keys') as $key) {
                $keys .= ', '.$this->wrap(is_string($key) ? $key : throw new InvalidArgumentException('Overlap keys must be column names.')).' with =';
            }

            return ["alter table {$this->wrapTable($blueprint)} add constraint {$this->wrap($blueprint->getTable().'_no_overlap')} exclude using gist (school_id with ={$keys}, {$range} with &&)"];
        });

        // A row points at two parents that must agree on $columns (an enrolment placement's enrolment and section
        // share year and class). A composite foreign key cannot say this, so a BEFORE INSERT OR UPDATE trigger
        // does. It reads the parents as the writer does (SECURITY INVOKER, under RLS) and raises only when both
        // are found and differ: a missing or other-school parent is left to the foreign keys and RLS, which give
        // their own errors. The message names the constraint and columns, never a value. `create or replace`,
        // because dropping the table (migrate:fresh) drops the trigger but not its function.
        PostgresGrammar::macro('compileMatchingParents', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $text = fn (string $key): string => $command->string($key)->toString();
            $name = $blueprint->getTable().'_'.$text('constraint');
            $columns = array_map(fn (mixed $column): string => is_string($column) ? $column : throw new InvalidArgumentException('Matching columns must be column names.'), (array) $command->get('columns'));
            $differs = implode(' or ', array_map(fn (string $column): string => "a.{$this->wrap($column)} is distinct from b.{$this->wrap($column)}", $columns));
            // Grammar::quoteString does not escape, so double any single quote ourselves.
            $message = str_replace("'", "''", "{$name}: the {$text('firstTable')} and the {$text('secondTable')} differ on ".implode(', ', $columns));
            $function = $this->wrap($name);

            return [
                "create or replace function {$function}() returns trigger language plpgsql as \$body\$
                begin
                    if exists (
                        select 1 from {$this->wrapTable($text('firstTable'))} a, {$this->wrapTable($text('secondTable'))} b
                        where a.id = new.{$this->wrap($text('first'))} and b.id = new.{$this->wrap($text('second'))} and ({$differs})
                    ) then
                        raise exception using errcode = 'check_violation', message = '{$message}';
                    end if;
                    return new;
                end
                \$body\$",
                "create trigger {$function} before insert or update on {$this->wrapTable($blueprint)} for each row execute function {$function}()",
            ];
        });

        PostgresGrammar::macro('compileDropMatchingParents', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $function = $this->wrap($blueprint->getTable().'_'.$command->string('constraint')->toString());

            return ["drop trigger if exists {$function} on {$this->wrapTable($blueprint)}", "drop function if exists {$function}()"];
        });

        // The mirror of matchingParents, seen from the first parent: when $columns of a row change, every child
        // row (in $childTable, by $childColumn) must still point at an other parent (by $otherColumn, in
        // $otherTable) with the same $columns. It is a constraint trigger deferred to the end of the transaction,
        // so one transaction may change the parent and move its children together (ChangeClass), while a lone
        // update that leaves a child mismatched fails at commit. It re-reads the rows as they are then (not NEW,
        // which is the row as it was written), as the writer (SECURITY INVOKER, under RLS).
        PostgresGrammar::macro('compileMatchingChildren', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $text = fn (string $key): string => $command->string($key)->toString();
            $name = $blueprint->getTable().'_'.$text('constraint');
            $columns = BlueprintMacros::columnNames($command->get('columns'));
            $differs = implode(' or ', array_map(fn (string $column): string => "a.{$this->wrap($column)} is distinct from b.{$this->wrap($column)}", $columns));
            $of = implode(', ', array_map(fn (string $column): string => $this->wrap($column), $columns));
            // Grammar::quoteString does not escape, so double any single quote ourselves.
            $message = str_replace("'", "''", "{$name}: the {$blueprint->getTable()} and the {$text('otherTable')} of its {$text('childTable')} differ on ".implode(', ', $columns));
            $function = $this->wrap($name);

            return [
                "create or replace function {$function}() returns trigger language plpgsql as \$body\$
                begin
                    if exists (
                        select 1 from {$this->wrapTable($blueprint)} a
                        join {$this->wrapTable($text('childTable'))} c on c.{$this->wrap($text('childColumn'))} = a.id
                        join {$this->wrapTable($text('otherTable'))} b on b.id = c.{$this->wrap($text('otherColumn'))}
                        where a.id = new.id and ({$differs})
                    ) then
                        raise exception using errcode = 'check_violation', message = '{$message}';
                    end if;
                    return null;
                end
                \$body\$",
                "create constraint trigger {$function} after update of {$of} on {$this->wrapTable($blueprint)} deferrable initially deferred for each row execute function {$function}()",
            ];
        });

        // $columns of a row never change once it exists: a BEFORE UPDATE trigger named {table}_immutable refuses.
        // The message names the columns, never a value.
        PostgresGrammar::macro('compileImmutableColumns', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $name = $blueprint->getTable().'_immutable';
            $columns = BlueprintMacros::columnNames($command->get('columns'));
            $changed = implode(' or ', array_map(fn (string $column): string => "new.{$this->wrap($column)} is distinct from old.{$this->wrap($column)}", $columns));
            $message = str_replace("'", "''", "{$name}: ".implode(', ', $columns).' cannot change');
            $function = $this->wrap($name);

            return [
                "create or replace function {$function}() returns trigger language plpgsql as \$body\$
                begin
                    if {$changed} then
                        raise exception using errcode = 'check_violation', message = '{$message}';
                    end if;
                    return new;
                end
                \$body\$",
                "create trigger {$function} before update on {$this->wrapTable($blueprint)} for each row execute function {$function}()",
            ];
        });

        // Insert-only (ARCHITECTURE 3.4, Fact): the app role loses UPDATE, DELETE and TRUNCATE, and a trigger named
        // {table}_insert_only refuses any UPDATE or DELETE statement by any role, the owner included. It fires per
        // statement, so it refuses even one that matches no row (an upsert's DO UPDATE fires it too: an insert-only
        // table takes ON CONFLICT DO NOTHING only).
        PostgresGrammar::macro('compileInsertOnly', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $name = $blueprint->getTable().'_insert_only';
            $message = str_replace("'", "''", "{$name}: rows of {$blueprint->getTable()} never change");
            $function = $this->wrap($name);
            $table = $this->wrapTable($blueprint);

            return [
                "revoke update, delete, truncate on {$table} from ".SchemaInspector::APP_ROLE,
                "create or replace function {$function}() returns trigger language plpgsql as \$body\$
                begin
                    raise exception using errcode = 'restrict_violation', message = '{$message}';
                end
                \$body\$",
                "drop trigger if exists {$function} on {$table}",
                "create trigger {$function} before update or delete on {$table} for each statement execute function {$function}()",
            ];
        });

        // A voidable fact or a decided document (A4, plan N4): a BEFORE UPDATE trigger named {table}_freeze refuses a
        // change to any column but $settableOnce, $changeable and updated_at, and a change of a settable-once column
        // once it holds a value. The row is compared whole (jsonb), so a column added later is frozen too. With
        // $when (SQL on OLD, written in the migration) only rows meeting it are frozen; a condition that is null (a null
        // status) freezes the row, failing closed. DELETE and TRUNCATE are
        // revoked from the app role. Re-applying replaces the trigger, so a later migration may change the lists.
        PostgresGrammar::macro('compileFreezeRows', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $list = fn (string $key): array => (array) $command->get($key) === [] ? [] : BlueprintMacros::columnNames($command->get($key));
            $settableOnce = $list('settableOnce');
            $changeable = $list('changeable');
            $name = $blueprint->getTable().'_freeze';
            $function = $this->wrap($name);
            $table = $this->wrapTable($blueprint);
            $literal = fn (string $text): string => "'".str_replace("'", "''", $text)."'";
            $allowed = 'array['.implode(', ', array_map($literal, array_values(array_unique([...$settableOnce, ...$changeable, 'updated_at'])))).']::text[]';
            $setTwice = $settableOnce === [] ? 'false' : implode(' or ', array_map(
                fn (string $column): string => "(old.{$this->wrap($column)} is not null and new.{$this->wrap($column)} is distinct from old.{$this->wrap($column)})",
                $settableOnce,
            ));
            $when = $command->get('when');
            $when = is_string($when) && $when !== '' ? $when : 'true';
            $frozen = str_replace("'", "''", "{$name}: a frozen row of {$blueprint->getTable()} cannot change");
            $once = str_replace("'", "''", "{$name}: ".implode(', ', $settableOnce).' can be set once only');

            return [
                "revoke delete, truncate on {$table} from ".SchemaInspector::APP_ROLE,
                "create or replace function {$function}() returns trigger language plpgsql as \$body\$
                begin
                    if not ({$when}) then
                        return new;
                    end if;
                    if (to_jsonb(new) - {$allowed}) is distinct from (to_jsonb(old) - {$allowed}) then
                        raise exception using errcode = 'restrict_violation', message = '{$frozen}';
                    end if;
                    if {$setTwice} then
                        raise exception using errcode = 'restrict_violation', message = '{$once}';
                    end if;
                    return new;
                end
                \$body\$",
                "drop trigger if exists {$function} on {$table}",
                "create trigger {$function} before update on {$table} for each row execute function {$function}()",
            ];
        });

        PostgresGrammar::macro('compileUniqueWhere', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $columns = implode(', ', array_map(fn (string $column): string => $this->wrap($column), BlueprintMacros::columnNames($command->get('columns'))));

            return ["create unique index {$this->wrap($command->string('index')->toString())} on {$this->wrapTable($blueprint)} ({$columns}) where {$command->string('where')->toString()}"];
        });

        PostgresGrammar::macro('compileEnumCheck', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $column = $command->string('column')->toString();
            $values = $command->get('values');

            if (! is_array($values)) {
                throw new InvalidArgumentException('An enum check needs a list of values.');
            }

            // Grammar::quoteString does not escape, so double any single quote ourselves.
            $literal = fn (string $text): string => "'".str_replace("'", "''", $text)."'";
            $list = implode(', ', array_map(
                fn (mixed $value): string => $literal(is_string($value) ? $value : throw new InvalidArgumentException('Enum check values must be strings.')),
                $values,
            ));
            $name = $this->wrap($blueprint->getTable().'_'.$column.'_check');
            $table = $this->wrapTable($blueprint);
            $enum = $command->string('enum')->toString();

            return [
                "alter table {$table} add constraint {$name} check ({$this->wrap($column)} in ({$list}))",
                // The schema conventions test reads this comment to compare the CHECK with the enum's current cases.
                "comment on column {$table}.{$this->wrap($column)} is {$literal('enum:'.$enum)}",
            ];
        });
    }

    private static function registerBlueprint(): void
    {
        // id, school_id (+ RESTRICT FK to schools), unique(school_id, id), index(school_id),
        // timestamps, and forced row-level security with the tenant_isolation policy.
        Blueprint::macro('tenant', function (): void {
            /** @var Blueprint $this */
            $this->uuid('id')->primary();
            $this->uuid('school_id');
            $this->foreign('school_id')->references('id')->on('schools')->restrictOnDelete();
            $this->unique(['school_id', 'id']);
            $this->index('school_id');
            $this->timestampsTz();
            $this->addCommand('tenantPolicy');
        });

        // A uuid column whose (school_id, column) must match a parent's (school_id, id).
        Blueprint::macro('tenantForeign', function (string $column, string $parentTable, bool $nullable = false): ColumnDefinition {
            /** @var Blueprint $this */
            $definition = $this->uuid($column);

            if ($nullable) {
                $definition->nullable();
            }

            $this->foreign(['school_id', $column])
                ->references(['school_id', 'id'])
                ->on($parentTable)
                ->restrictOnDelete();
            $this->index(['school_id', $column]);

            return $definition;
        });

        // Nullable email and phone, stored normalised (CHECKed), each with the single-column index the
        // identity lookups use (on the schema allow-list for the People contact tables).
        Blueprint::macro('contacts', function (): void {
            /** @var Blueprint $this */
            $this->text('email')->nullable();
            $this->text('phone')->nullable();
            $this->index('email');
            $this->index('phone');
            $this->addCommand('contactChecks');
        });

        // A money column (ARCHITECTURE 3.2): bigint chhetrum named `amount` or `*_amount`, with CHECK {table}_{column}_sign
        // that it is >= 0, or > 0 when $positive (SchemaInspector check 4 requires both). The sign of an amount is
        // carried by a kind or a side column. Chain ->nullable() for an optional amount.
        Blueprint::macro('money', function (string $column, bool $positive = false): ColumnDefinition {
            /** @var Blueprint $this */
            if (! SchemaInspector::isMoneyColumn($column)) {
                throw new InvalidArgumentException("A money column is named amount or *_amount, not [{$column}].");
            }

            // The column first: on an existing table (Schema::table) its CHECK can only name a column already added.
            $definition = $this->bigInteger($column);
            $this->checkConstraint("{$column}_sign", "\"{$column}\" ".($positive ? '> 0' : '>= 0'));

            return $definition;
        });

        // A named CHECK on the table. $expression is SQL written in the migration, never user input.
        Blueprint::macro('checkConstraint', function (string $name, string $expression): void {
            /** @var Blueprint $this */
            $this->addCommand('checkConstraint', ['constraint' => $name, 'expression' => $expression]);
        });

        // Removes what checkConstraint created (for a migration's down()).
        Blueprint::macro('dropCheckConstraint', function (string $name): void {
            /** @var Blueprint $this */
            $this->addCommand('dropCheckConstraint', ['constraint' => $name]);
        });

        // Rows of one school (and of the same $keys, when given) may not have overlapping [start, end] dates.
        Blueprint::macro('noOverlappingDates', function (string $start, string $end, array $keys = []): void {
            /** @var Blueprint $this */
            $this->addCommand('noOverlappingDates', ['start' => $start, 'end' => $end, 'keys' => $keys]);
        });

        // Each row's $first parent (in $firstTable) and $second parent (in $secondTable) must have equal $columns,
        // checked by a trigger named {table}_{$name}. Table and column names are written in the migration.
        Blueprint::macro('matchingParents', function (string $name, string $first, string $firstTable, string $second, string $secondTable, array $columns): void {
            /** @var Blueprint $this */
            $this->addCommand('matchingParents', [
                'constraint' => $name, 'first' => $first, 'firstTable' => $firstTable,
                'second' => $second, 'secondTable' => $secondTable, 'columns' => $columns,
            ]);
        });

        // Removes what matchingParents created (for a migration's down()).
        Blueprint::macro('dropMatchingParents', function (string $name): void {
            /** @var Blueprint $this */
            $this->addCommand('dropMatchingParents', ['constraint' => $name]);
        });

        // When $columns of a row change, each child row ($childTable.$childColumn) must still point, through
        // $otherColumn, at a row of $otherTable with the same $columns. Checked at the end of the transaction by
        // a deferred constraint trigger named {table}_{$name}.
        Blueprint::macro('matchingChildren', function (string $name, string $childTable, string $childColumn, string $otherColumn, string $otherTable, array $columns): void {
            /** @var Blueprint $this */
            $this->addCommand('matchingChildren', [
                'constraint' => $name, 'childTable' => $childTable, 'childColumn' => $childColumn,
                'otherColumn' => $otherColumn, 'otherTable' => $otherTable, 'columns' => $columns,
            ]);
        });

        // Removes what matchingChildren created.
        Blueprint::macro('dropMatchingChildren', function (string $name): void {
            /** @var Blueprint $this */
            $this->addCommand('dropMatchingParents', ['constraint' => $name]);
        });

        // $columns can never be updated on this table (trigger {table}_immutable; one per table).
        Blueprint::macro('immutableColumns', function (array $columns): void {
            /** @var Blueprint $this */
            $this->addCommand('immutableColumns', ['columns' => $columns]);
        });

        // Removes what immutableColumns created.
        Blueprint::macro('dropImmutableColumns', function (): void {
            /** @var Blueprint $this */
            $this->addCommand('dropMatchingParents', ['constraint' => 'immutable']);
        });

        // The approval columns of a document (ARCHITECTURE 3.13): who submitted it and when, who decided it, when, how
        // (ApprovalDecision) and why. The state lives on the document; ApprovalGuard decides who may decide it. A
        // decision comes with its decider and time, or none of them does (CHECK {table}_decision_complete).
        Blueprint::macro('approvable', function (): void {
            /** @var Blueprint $this */
            $this->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $this->timestampTz('submitted_at')->nullable();
            $this->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $this->timestampTz('decided_at')->nullable();
            $this->enum_check('decision', ApprovalDecision::class)->nullable();
            $this->text('decision_reason')->nullable();
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $this->index('submitted_by_user_id');
            $this->index('decided_by_user_id');
            $this->checkConstraint('decision_complete', '(decision is null) = (decided_at is null) and (decision is null) = (decided_by_user_id is null)');
        });

        // Makes the table insert-only (compileInsertOnly). Call it in Schema::create or later in Schema::table.
        Blueprint::macro('insertOnly', function (): void {
            /** @var Blueprint $this */
            $this->addCommand('insertOnly');
        });

        // Freezes each row once written, but for $settableOnce (set once from null) and $changeable (moved by its
        // Actions) columns and updated_at; only rows meeting $when (SQL on OLD) when it is given (compileFreezeRows).
        Blueprint::macro('freezeRows', function (array $settableOnce = [], array $changeable = [], ?string $when = null): void {
            /** @var Blueprint $this */
            $this->addCommand('freezeRows', ['settableOnce' => $settableOnce, 'changeable' => $changeable, 'when' => $when]);
        });

        // A unique index over $columns that only covers rows matching $where (SQL written in the migration).
        // $name is the whole index name (checkConstraint and the trigger macros prefix the table themselves;
        // this one does not, and the indexes already created keep their names).
        Blueprint::macro('uniqueWhere', function (string $name, array $columns, string $where): void {
            /** @var Blueprint $this */
            $this->addCommand('uniqueWhere', ['index' => $name, 'columns' => $columns, 'where' => $where]);
        });

        // A text column limited to the values of a backed enum, or to the subset a static method of the enum
        // returns ($cases, e.g. Role::staff). The comment records which, so check 7 can spot drift either way.
        Blueprint::macro('enum_check', function (string $column, string $enum, ?string $cases = null): ColumnDefinition {
            /** @var Blueprint $this */
            /** @var class-string<BackedEnum> $enum */
            $definition = $this->text($column);
            $this->addCommand('enumCheck', [
                'column' => $column,
                'enum' => $cases === null ? $enum : "{$enum}::{$cases}",
                'values' => array_map(fn (BackedEnum $case): string => (string) $case->value, EnumCases::of($enum, $cases)),
            ]);

            return $definition;
        });

        // Rebuilds the enum_check CHECK of an existing column from the enum's cases as they are now (after a case
        // is added or removed). The old CHECK is dropped if it exists, so the migration gives the same result on
        // a database built before the change and on one built from scratch after it.
        Blueprint::macro('replaceEnumCheck', function (string $column, string $enum, ?string $cases = null): void {
            /** @var Blueprint $this */
            /** @var class-string<BackedEnum> $enum */
            $this->addCommand('dropCheckConstraint', ['constraint' => "{$column}_check"]);
            $this->addCommand('enumCheck', [
                'column' => $column,
                'enum' => $cases === null ? $enum : "{$enum}::{$cases}",
                'values' => array_map(fn (BackedEnum $case): string => (string) $case->value, EnumCases::of($enum, $cases)),
            ]);
        });
    }
}
