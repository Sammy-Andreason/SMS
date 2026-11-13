<?php

declare(strict_types=1);

namespace App\Platform\Database;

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
                "alter table {$table} add constraint {$name('phone_e164')} check (phone is null or phone ~ '^\\+975(16|17|77)[0-9]{6}$')",
            ];
        });

        PostgresGrammar::macro('compileCheckConstraint', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            return ["alter table {$this->wrapTable($blueprint)} add constraint {$this->wrap($blueprint->getTable().'_'.$command->string('constraint')->toString())} check ({$command->string('expression')->toString()})"];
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

        PostgresGrammar::macro('compileUniqueWhere', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $columns = implode(', ', array_map(fn (mixed $column): string => $this->wrap(is_string($column) ? $column : ''), (array) $command->get('columns')));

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

        // A named CHECK on the table. $expression is SQL written in the migration, never user input.
        Blueprint::macro('checkConstraint', function (string $name, string $expression): void {
            /** @var Blueprint $this */
            $this->addCommand('checkConstraint', ['constraint' => $name, 'expression' => $expression]);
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

        // A unique index over $columns that only covers rows matching $where (SQL written in the migration).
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
    }
}
