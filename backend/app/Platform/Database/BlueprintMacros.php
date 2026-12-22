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

    /** The trigger (and function) of insertOnly() is {table}_insert_only. SchemaInspector looks for it by name. */
    public const string INSERT_ONLY_SUFFIX = '_insert_only';

    /** The trigger (and function) of freezeRows() is {table}_freeze. SchemaInspector looks for it by name. */
    public const string FREEZE_SUFFIX = '_freeze';

    /** The trigger (and function) of approvable() is {table}_decided. SchemaInspector looks for it by name. */
    public const string DECIDED_SUFFIX = '_decided';

    /** The deferred constraint trigger of linesSumTo() is {lines table}_sum, on the lines and on their parent. */
    public const string LINES_SUM_SUFFIX = '_sum';

    /** The columns approvable() adds (ARCHITECTURE 3.13). */
    public const array APPROVAL_COLUMNS = ['submitted_by_user_id', 'submitted_at', 'decided_by_user_id', 'decided_at', 'decision', 'decision_reason'];

    /**
     * The transaction-local setting that lets the table's owner delete or truncate an insert-only table: only tests
     * use it, to clean up rows a race test committed (ActsInSchool::purgeFacts). The app role cannot use it, since
     * it holds no DELETE grant there, and the trigger checks the session user is the owner.
     */
    public const string PURGE_FACTS = 'sms.purge_facts';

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

    /** $text as a quoted SQL string literal. Grammar::quoteString does not escape, so single quotes are doubled here. */
    public static function sqlLiteral(string $text): string
    {
        return "'".str_replace("'", "''", $text)."'";
    }

    /**
     * The statements of one of our triggers (public for the grammar macros, which run bound to the grammar): its
     * plpgsql function {$name}() with $body (declarations, then begin ... end), and the trigger {$name} on the
     * table, fired $timing ("before update") $level ("for each row"). The function is `create or replace`, because
     * dropping the table (migrate:fresh) drops the trigger but not its function. $replace drops the trigger first,
     * so the macro may be applied again.
     *
     * @return list<string>
     */
    public static function triggerFor(PostgresGrammar $grammar, Blueprint $blueprint, string $name, string $timing, string $level, string $body, bool $replace): array
    {
        $function = $grammar->wrap($name);
        $table = $grammar->wrapTable($blueprint);

        return [
            self::functionFor($grammar, $name, $body),
            ...($replace ? ["drop trigger if exists {$function} on {$table}"] : []),
            "create trigger {$function} {$timing} on {$table} {$level} execute function {$function}()",
        ];
    }

    /** The statement making (or replacing) the plpgsql trigger function {$name}() with $body. */
    public static function functionFor(PostgresGrammar $grammar, string $name, string $body): string
    {
        return "create or replace function {$grammar->wrap($name)}() returns trigger language plpgsql as \$body\$
                {$body}
                \$body\$";
    }

    /**
     * The statement that records a trigger's column lists as its comment (JSON), which SchemaInspector::triggerLists
     * reads back for the guard rails. Dropping the trigger drops its comment, so a re-applied macro writes it again.
     *
     * @param  array<string, list<string>>  $lists
     */
    public static function listsComment(PostgresGrammar $grammar, Blueprint $blueprint, string $trigger, array $lists): string
    {
        return "comment on trigger {$grammar->wrap($trigger)} on {$grammar->wrapTable($blueprint)} is ".self::sqlLiteral((string) json_encode($lists));
    }

    /** A plpgsql statement raising $message (which names the trigger first, so Violation finds it) with $code. */
    public static function raiseFor(string $message, string $code): string
    {
        return "raise exception using errcode = '{$code}', message = ".self::sqlLiteral($message).';';
    }

    /**
     * freezeRows()'s exits, checked: column => the values a frozen row may leave its frozen state to. Only a
     * changeable column can move at all, and an exit means nothing without a condition.
     *
     * @param  list<string>  $changeable
     * @return array<string, non-empty-list<string>>
     */
    public static function exits(mixed $exitTo, array $changeable, bool $conditional): array
    {
        $exits = [];

        foreach (is_array($exitTo) ? $exitTo : [] as $column => $values) {
            if (! is_string($column) || ! in_array($column, $changeable, true) || ! is_array($values) || $values === []) {
                throw new InvalidArgumentException('An exit is a changeable column with the values it may move to.');
            }
            $exits[$column] = array_values(array_map(fn (mixed $value): string => is_string($value) ? $value : throw new InvalidArgumentException('Exit values must be strings.'), $values));
        }

        if ($exits !== [] && ! $conditional) {
            throw new InvalidArgumentException('An exit needs a condition (when) to leave.');
        }

        return $exits;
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
        // (needs the btree_gist extension). A null end is open-ended. With $where (a condition on the row, written in
        // the migration), only the rows meeting it are compared: a partial exclusion constraint.
        PostgresGrammar::macro('compileNoOverlappingDates', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $range = "daterange({$this->wrap($command->string('start')->toString())}, {$this->wrap($command->string('end')->toString())}, '[]')";
            $keys = '';
            foreach ((array) $command->get('keys') as $key) {
                $keys .= ', '.$this->wrap(is_string($key) ? $key : throw new InvalidArgumentException('Overlap keys must be column names.')).' with =';
            }
            $where = $command->get('where');
            $partial = is_string($where) ? " where ({$where})" : '';

            return ["alter table {$this->wrapTable($blueprint)} add constraint {$this->wrap($blueprint->getTable().'_'.$command->string('constraint')->toString())} exclude using gist (school_id with ={$keys}, {$range} with &&){$partial}"];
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
            $message = BlueprintMacros::sqlLiteral("{$name}: the {$text('firstTable')} and the {$text('secondTable')} differ on ".implode(', ', $columns));
            $function = $this->wrap($name);

            return [
                "create or replace function {$function}() returns trigger language plpgsql as \$body\$
                begin
                    if exists (
                        select 1 from {$this->wrapTable($text('firstTable'))} a, {$this->wrapTable($text('secondTable'))} b
                        where a.id = new.{$this->wrap($text('first'))} and b.id = new.{$this->wrap($text('second'))} and ({$differs})
                    ) then
                        raise exception using errcode = 'check_violation', message = {$message};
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
            $message = BlueprintMacros::sqlLiteral("{$name}: the {$blueprint->getTable()} and the {$text('otherTable')} of its {$text('childTable')} differ on ".implode(', ', $columns));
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
                        raise exception using errcode = 'check_violation', message = {$message};
                    end if;
                    return null;
                end
                \$body\$",
                "create constraint trigger {$function} after update of {$of} on {$this->wrapTable($blueprint)} deferrable initially deferred for each row execute function {$function}()",
            ];
        });

        // $columns of a row never change once it exists: a BEFORE UPDATE trigger named {table}_immutable refuses.
        // The message names the columns, never a value. Not replaceable: it has run in migrations as a plain
        // `create trigger`, and applying it twice stays the mistake it was.
        PostgresGrammar::macro('compileImmutableColumns', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $name = $blueprint->getTable().'_immutable';
            $columns = BlueprintMacros::columnNames($command->get('columns'));
            $changed = implode(' or ', array_map(fn (string $column): string => "new.{$this->wrap($column)} is distinct from old.{$this->wrap($column)}", $columns));
            $raise = BlueprintMacros::raiseFor("{$name}: ".implode(', ', $columns).' cannot change', 'check_violation');

            return BlueprintMacros::triggerFor($this, $blueprint, $name, 'before update', 'for each row', "begin
                    if {$changed} then
                        {$raise}
                    end if;
                    return new;
                end", replace: false);
        });

        // A row never changes once $column is set (an ended link, say): a trigger named {table}_frozen_once_{column}
        // refuses any update of such a row that changes anything, for any role, the column itself included, so it can
        // never be cleared again. Rows with $column null change freely. The grants are left as they are (unlike
        // freezeRows, nothing is revoked). The message names no value. It runs AFTER UPDATE, as freezeRows does, so
        // it sees the row as written, after every BEFORE trigger (one named after it could otherwise change NEW past
        // a BEFORE check). Every column is frozen, so a later migration that fills a new column of such rows with an
        // UPDATE is refused on them (add the column with a default instead), and nothing can repoint their user ids.
        PostgresGrammar::macro('compileFreezeOnceSet', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $column = BlueprintMacros::columnNames([$command->get('column')])[0];
            $name = $blueprint->getTable().'_frozen_once_'.$column;
            $raise = BlueprintMacros::raiseFor("{$name}: a row of {$blueprint->getTable()} with {$column} set cannot change", 'check_violation');

            return BlueprintMacros::triggerFor($this, $blueprint, $name, 'after update', 'for each row', "begin
                    if old.{$this->wrap($column)} is not null and to_jsonb(new) is distinct from to_jsonb(old) then
                        {$raise}
                    end if;
                    return null;
                end", replace: false);
        });

        // Insert-only (ARCHITECTURE 3.4, Fact): the app role loses UPDATE, DELETE and TRUNCATE, and a trigger named
        // {table}_insert_only refuses any UPDATE, DELETE or TRUNCATE statement by any role, the owner included. It
        // fires per statement, so it refuses even one that matches no row (an upsert's DO UPDATE fires it too: an
        // insert-only table takes ON CONFLICT DO NOTHING only). The one way through is the owner's purge
        // (PURGE_FACTS): a DELETE or TRUNCATE by the table's owner (looked up, not named) with the setting on.
        PostgresGrammar::macro('compileInsertOnly', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $name = $blueprint->getTable().BlueprintMacros::INSERT_ONLY_SUFFIX;
            $raise = BlueprintMacros::raiseFor("{$name}: rows of {$blueprint->getTable()} never change", 'restrict_violation');
            $purge = BlueprintMacros::sqlLiteral(BlueprintMacros::PURGE_FACTS);

            return [
                "revoke update, delete, truncate on {$this->wrapTable($blueprint)} from ".SchemaInspector::APP_ROLE,
                ...BlueprintMacros::triggerFor($this, $blueprint, $name, 'before update or delete or truncate', 'for each statement', "begin
                    if tg_op in ('DELETE', 'TRUNCATE') and current_setting({$purge}, true) = 'on'
                        and session_user = (select pg_get_userbyid(c.relowner) from pg_class c where c.oid = tg_relid) then
                        return null;
                    end if;
                    {$raise}
                end", replace: true),
            ];
        });

        // A voidable fact or a decided document (A4, plan N4): a trigger named {table}_freeze refuses a change to any
        // column but $settableOnce, $changeable and updated_at, and a change of a settable-once column once it
        // holds a value. The row is compared whole (jsonb), so a column added later is frozen too. It runs AFTER
        // UPDATE, so it sees the row as written, after every BEFORE trigger.
        //
        // With $when (a condition on the row, written in the migration as `old.<column>`), only rows meeting it are
        // frozen; a condition that is null freezes the row (fail closed). $exitTo (column => values, changeable
        // columns only) names terminal states: a row whose exit column holds an exit value is frozen too, and that
        // column never changes again. From a $when state, each exit column stays as it is or moves to an exit value
        // (never to null), and the row may not leave $when except into an exit: otherwise a changeable status could
        // move out and free the row for a second update. Every generated condition that can be null is tested with
        // `is true` / `is not true`, so a null refuses rather than lets through.
        //
        // DELETE and TRUNCATE are revoked from the app role. Re-applying replaces the trigger, so a later migration
        // may change the lists.
        PostgresGrammar::macro('compileFreezeRows', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $list = fn (string $key): array => (array) $command->get($key) === [] ? [] : BlueprintMacros::columnNames($command->get($key));
            $settableOnce = $list('settableOnce');
            $changeable = $list('changeable');
            $when = $command->get('when');
            $when = is_string($when) && $when !== '' ? $when : null;
            $exits = BlueprintMacros::exits($command->get('exitTo'), $changeable, $when !== null);
            $name = $blueprint->getTable().BlueprintMacros::FREEZE_SUFFIX;
            $allowed = 'array['.implode(', ', array_map(BlueprintMacros::sqlLiteral(...), array_values(array_unique([...$settableOnce, ...$changeable, 'updated_at'])))).']::text[]';
            $setTwice = $settableOnce === [] ? 'false' : implode(' or ', array_map(
                fn (string $column): string => "(old.{$this->wrap($column)} is not null and new.{$this->wrap($column)} is distinct from old.{$this->wrap($column)})",
                $settableOnce,
            ));
            // Per exit column: the row (old or new) holds an exit value; from a $when state the column stays or moves
            // to an exit value (null is neither); at an exit it changes.
            $atOld = $atNew = $movesWell = $changes = [];
            foreach ($exits as $column => $values) {
                $wrapped = $this->wrap($column);
                $list = implode(', ', array_map(BlueprintMacros::sqlLiteral(...), $values));
                $atOld[] = "old.{$wrapped} in ({$list})";
                $atNew[] = "new.{$wrapped} in ({$list})";
                $movesWell[] = "(new.{$wrapped} is not distinct from old.{$wrapped} or new.{$wrapped} in ({$list}))";
                $changes[] = "new.{$wrapped} is distinct from old.{$wrapped}";
            }
            $atExitOld = '('.($atOld === [] ? 'false' : implode(' or ', $atOld)).') is true';
            $atExitNew = '('.($atNew === [] ? 'false' : implode(' or ', $atNew)).') is true';
            $exitMovesWell = '('.($movesWell === [] ? 'true' : implode(' and ', $movesWell)).') is not true';
            $exitChanges = $changes === [] ? 'false' : implode(' or ', $changes);
            $table = $blueprint->getTable();
            // `use_column`: inside each subquery `old` names the row being tested (the old row, then the new one),
            // so one condition written on old.<column> is evaluated on both.
            $meets = fn (string $row): string => $when === null ? 'true' : "(select ({$when}) from (select ({$row}).*) as old) is not false";
            $raise = fn (string $message): string => BlueprintMacros::raiseFor("{$name}: {$message}", 'restrict_violation');

            return [
                "revoke delete, truncate on {$this->wrapTable($blueprint)} from ".SchemaInspector::APP_ROLE,
                ...BlueprintMacros::triggerFor($this, $blueprint, $name, 'after update', 'for each row', "#variable_conflict use_column
                declare
                    at_exit boolean := {$atExitOld};
                begin
                    if not at_exit and not ({$meets('old')}) then
                        return null;
                    end if;
                    if (to_jsonb(new) - {$allowed}) is distinct from (to_jsonb(old) - {$allowed}) then
                        {$raise("a frozen row of {$table} cannot change")}
                    end if;
                    if {$setTwice} then
                        {$raise(implode(', ', $settableOnce).' can be set once only')}
                    end if;
                    if at_exit then
                        if {$exitChanges} then
                            {$raise("a row of {$table} at an exit cannot leave it")}
                        end if;
                    elsif {$exitMovesWell} or ({$meets('new')} or {$atExitNew}) is not true then
                        {$raise("a frozen row of {$table} may leave its frozen state only to a listed exit")}
                    end if;
                    return null;
                end", replace: true),
                BlueprintMacros::listsComment($this, $blueprint, $name, ['settableOnce' => $settableOnce, 'changeable' => $changeable]),
            ];
        });

        // An approvable document, once decided, keeps what was decided (ARCHITECTURE 3.13): a BEFORE INSERT OR UPDATE
        // trigger named {table}_decided refuses inserting a row already decided (a decision is made on a submitted
        // row, by an Action that checks who decides, never written in with the row), and any change to the six approval columns and to $decides (the columns the
        // decision covers: the amount, what it is for) once old.decision is not null; and submitted_by_user_id,
        // once set, never changes (the maker cannot be swapped before the decision either). Columns not listed (a
        // status the Actions move on, a void stamp) stay free; a freezeRows() on the same table guards those. The
        // columns are referenced directly, so a misspelt one fails every UPDATE of the table (plpgsql resolves
        // new."col" at run time, not when the function is made); the approvals guard rail checks each listed column
        // exists. Not replaceable.
        PostgresGrammar::macro('compileApprovableDecided', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $name = $blueprint->getTable().BlueprintMacros::DECIDED_SUFFIX;
            $decides = (array) $command->get('decides') === [] ? [] : BlueprintMacros::columnNames($command->get('decides'));
            $guarded = array_values(array_unique([...BlueprintMacros::APPROVAL_COLUMNS, ...$decides]));
            $changed = implode(' or ', array_map(fn (string $column): string => "new.{$this->wrap($column)} is distinct from old.{$this->wrap($column)}", $guarded));
            $maker = $this->wrap('submitted_by_user_id');
            $kept = $decides === [] ? 'its decision' : 'its decision and '.implode(', ', $decides);

            return [
                ...BlueprintMacros::triggerFor($this, $blueprint, $name, 'before insert or update', 'for each row', "begin
                    if tg_op = 'INSERT' then
                        if new.decision is not null then
                            ".BlueprintMacros::raiseFor("{$name}: a row of {$blueprint->getTable()} is decided after it is written, never with it", 'restrict_violation')."
                        end if;
                        return new;
                    end if;
                    if old.{$maker} is not null and new.{$maker} is distinct from old.{$maker} then
                        ".BlueprintMacros::raiseFor("{$name}: submitted_by_user_id cannot change once set", 'restrict_violation')."
                    end if;
                    if old.decision is not null and ({$changed}) then
                        ".BlueprintMacros::raiseFor("{$name}: a decided row of {$blueprint->getTable()} keeps {$kept}", 'restrict_violation').'
                    end if;
                    return new;
                end', replace: false),
                BlueprintMacros::listsComment($this, $blueprint, $name, ['decides' => $decides]),
            ];
        });

        // The lines of a parent add up to it (ARCHITECTURE 4.2: a journal's debits and credits; a payment's lines):
        // each of $sums, summed over the parent's lines, equals the parent's $total, and the parent has at least
        // $minLines lines. A deferred constraint trigger named {lines}_sum checks it at commit, or when the writer
        // runs `set constraints {lines}_sum immediate`. It sits on both tables under the one name (SET CONSTRAINTS
        // takes every trigger of that name), so a parent written with no line at all is refused too: a trigger on
        // the lines alone never fires for it. Both run the one function, told by their argument which column of
        // the row names the parent. $total may name several columns of the parent: the lines then add up to their sum
        // (a bill payment's allocations settle its amount and the tax deducted, plan E3). It reads, never locks (an insert-only table cannot be locked by the app role),
        // and runs once per row written: a parent of n lines is summed n + 1 times at commit (about 0.2 ms a line).
        // Meant for insert-only lines and a parent whose total never changes, so it fires on INSERT only. The two
        // refusals are named apart: {lines}_sum_count (too few lines) and {lines}_sum (the sums).
        PostgresGrammar::macro('compileLinesSumTo', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $lines = $blueprint->getTable();
            $name = $lines.BlueprintMacros::LINES_SUM_SUFFIX;
            $function = $this->wrap($name);
            $parentTable = $command->string('parentTable')->toString();
            $foreignKey = $command->string('foreignKey')->toString();
            $totals = BlueprintMacros::columnNames((array) $command->get('total'));
            $total = implode(' + ', $totals);
            $parentTotal = implode(' + ', array_map(fn (string $column): string => "p.{$this->wrap($column)}", $totals));
            $sums = BlueprintMacros::columnNames($command->get('sums'));
            $minLines = $command->integer('minLines');
            $addsUp = implode(' and ', array_map(fn (string $column): string => "sum(l.{$this->wrap($column)}) = {$parentTotal}", $sums));
            $tooFew = BlueprintMacros::raiseFor("{$name}_count: a row of {$parentTable} needs at least {$minLines} {$lines}", 'check_violation');
            $wrong = BlueprintMacros::raiseFor("{$name}: the ".implode(', ', $sums)." of the {$lines} of a row of {$parentTable} do not each add up to its {$total}", 'check_violation');

            return [
                BlueprintMacros::functionFor($this, $name, "declare
                    parent_id uuid := (to_jsonb(new) ->> tg_argv[0])::uuid;
                    enough boolean;
                    adds_up boolean;
                begin
                    select count(*) >= {$minLines}, ({$addsUp}) is true into enough, adds_up
                        from {$this->wrapTable($blueprint)} l join {$this->wrapTable($parentTable)} p on p.id = l.{$this->wrap($foreignKey)}
                        where l.{$this->wrap($foreignKey)} = parent_id group by p.id;
                    if enough is not true then
                        {$tooFew}
                    end if;
                    if adds_up is not true then
                        {$wrong}
                    end if;
                    return null;
                end"),
                "create constraint trigger {$function} after insert on {$this->wrapTable($blueprint)} deferrable initially deferred for each row execute function {$function}(".BlueprintMacros::sqlLiteral($foreignKey).')',
                "create constraint trigger {$function} after insert on {$this->wrapTable($parentTable)} deferrable initially deferred for each row execute function {$function}('id')",
            ];
        });

        // Removes linesSumTo's trigger from the parent table (the lines table's goes with the table).
        PostgresGrammar::macro('compileDropLinesSumTo', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $function = $this->wrap($blueprint->getTable().BlueprintMacros::LINES_SUM_SUFFIX);

            return [
                "drop trigger if exists {$function} on {$this->wrapTable($command->string('parentTable')->toString())}",
                "drop trigger if exists {$function} on {$this->wrapTable($blueprint)}",
            ];
        });

        PostgresGrammar::macro('compileUniqueWhere', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $columns = implode(', ', array_map(fn (string $column): string => $this->wrap($column), BlueprintMacros::columnNames($command->get('columns'))));

            return ["create unique index {$this->wrap($command->string('index')->toString())} on {$this->wrapTable($blueprint)} ({$columns}) where {$command->string('where')->toString()}"];
        });

        PostgresGrammar::macro('compileIndexWhere', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $columns = implode(', ', array_map(fn (string $column): string => $this->wrap($column), BlueprintMacros::columnNames($command->get('columns'))));

            return ["create index {$this->wrap($command->string('index')->toString())} on {$this->wrapTable($blueprint)} ({$columns}) where {$command->string('where')->toString()}"];
        });

        PostgresGrammar::macro('compileEnumCheck', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $column = $command->string('column')->toString();
            $values = $command->get('values');

            if (! is_array($values)) {
                throw new InvalidArgumentException('An enum check needs a list of values.');
            }

            $literal = BlueprintMacros::sqlLiteral(...);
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

        // Drops the constraint {table}_{$name} of any kind (an exclusion from noOverlappingDates, `{table}_no_overlap`):
        // the same `alter table … drop constraint if exists` as dropCheckConstraint, under a name that says so.
        Blueprint::macro('dropConstraint', function (string $name): void {
            /** @var Blueprint $this */
            $this->addCommand('dropCheckConstraint', ['constraint' => $name]);
        });

        // Rows of one school (and of the same $keys, when given; of those meeting $where, when given) may not have
        // overlapping [start, end] dates. The constraint is {table}_{$name}: a table's second such rule names its own.
        Blueprint::macro('noOverlappingDates', function (string $start, string $end, array $keys = [], ?string $where = null, string $name = 'no_overlap'): void {
            /** @var Blueprint $this */
            $this->addCommand('noOverlappingDates', ['start' => $start, 'end' => $end, 'keys' => $keys, 'where' => $where, 'constraint' => $name]);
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

        // Freezes each row once $column is set (compileFreezeOnceSet); DELETE stays as granted.
        Blueprint::macro('freezeOnceSet', function (string $column): void {
            /** @var Blueprint $this */
            $this->addCommand('freezeOnceSet', ['column' => $column]);
        });

        // Removes what freezeOnceSet created.
        Blueprint::macro('dropFreezeOnceSet', function (string $column): void {
            /** @var Blueprint $this */
            $this->addCommand('dropMatchingParents', ['constraint' => 'frozen_once_'.$column]);
        });

        // Removes what immutableColumns created.
        Blueprint::macro('dropImmutableColumns', function (): void {
            /** @var Blueprint $this */
            $this->addCommand('dropMatchingParents', ['constraint' => 'immutable']);
        });

        // The approval columns of a document (ARCHITECTURE 3.13): who submitted it and when, who decided it, when, how
        // (ApprovalDecision) and why. The state lives on the document; ApprovalGuard decides who may decide it. A
        // decision comes with its decider and time, or none of them does (CHECK {table}_decision_complete). Once
        // decided, the approval columns and $decides (the columns the decision covers) never change; the maker never
        // changes once set; and no row is inserted already decided (trigger {table}_decided, compileApprovableDecided).
        Blueprint::macro('approvable', function (array $decides = []): void {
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
            $this->addCommand('approvableDecided', ['decides' => $decides]);
        });

        // Makes the table insert-only (compileInsertOnly). Call it in Schema::create or later in Schema::table.
        Blueprint::macro('insertOnly', function (): void {
            /** @var Blueprint $this */
            $this->addCommand('insertOnly');
        });

        // Freezes each row once written, but for $settableOnce (set once from null) and $changeable (moved by its
        // Actions) columns and updated_at; only rows meeting $when (SQL on old.<column>) when it is given, which may
        // leave that state only to $exitTo (column => values) (compileFreezeRows).
        Blueprint::macro('freezeRows', function (array $settableOnce = [], array $changeable = [], ?string $when = null, array $exitTo = []): void {
            /** @var Blueprint $this */
            $this->addCommand('freezeRows', ['settableOnce' => $settableOnce, 'changeable' => $changeable, 'when' => $when, 'exitTo' => $exitTo]);
        });

        // This table's rows of one parent add up to it, and are at least $minLines (compileLinesSumTo).
        // $total is the parent's column, or a list of its columns whose sum the lines make up.
        Blueprint::macro('linesSumTo', function (string $foreignKey, string $parentTable, string|array $total, array $sums, int $minLines = 1): void {
            /** @var Blueprint $this */
            if ($minLines < 1) {
                throw new InvalidArgumentException('A parent needs at least one line.');
            }
            $this->addCommand('linesSumTo', ['foreignKey' => $foreignKey, 'parentTable' => $parentTable, 'total' => $total, 'sums' => $sums, 'minLines' => $minLines]);
        });

        // Removes what linesSumTo created (for a migration's down(), before the lines table is dropped).
        Blueprint::macro('dropLinesSumTo', function (string $parentTable): void {
            /** @var Blueprint $this */
            $this->addCommand('dropLinesSumTo', ['parentTable' => $parentTable]);
        });

        // A unique index over $columns that only covers rows matching $where (SQL written in the migration).
        // $name is the whole index name (checkConstraint and the trigger macros prefix the table themselves;
        // this one does not, and the indexes already created keep their names).
        Blueprint::macro('uniqueWhere', function (string $name, array $columns, string $where): void {
            /** @var Blueprint $this */
            $this->addCommand('uniqueWhere', ['index' => $name, 'columns' => $columns, 'where' => $where]);
        });

        // An index (not unique) over $columns that only covers rows matching $where (SQL written in the migration): a
        // read that filters on $where finds its rows without scanning the rest. $name is the whole index name, as
        // uniqueWhere's; $table->dropIndex($name) removes it.
        Blueprint::macro('indexWhere', function (string $name, array $columns, string $where): void {
            /** @var Blueprint $this */
            $this->addCommand('indexWhere', ['index' => $name, 'columns' => $columns, 'where' => $where]);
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
