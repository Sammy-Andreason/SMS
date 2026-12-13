#!/usr/bin/env bash
# Creates the Postgres roles and the sms / sms_test databases. Safe to re-run.
# With TEST_DB_NAME=sms_test_<letters> set (a second worktree's test database,
# Tests\Support\TestDatabaseName), creates that one too; any other value but
# sms_test is refused before Postgres is touched.
#
# Run as a Postgres superuser. By default psql picks the connection from the
# environment, so locally that is the current OS user over the local socket.
# Override with SMS_DB_SUPERUSER / SMS_DB_HOST / SMS_DB_PORT (CI uses
# postgres@localhost; the superuser's password comes from PGPASSWORD).
# Passwords for the roles default to the local-dev values in .env.example;
# override with SMS_OWNER_PASSWORD / SMS_APP_PASSWORD.
set -euo pipefail

cd "$(dirname "$0")/.."

extra_db=""
if [[ -n "${TEST_DB_NAME:-}" && "$TEST_DB_NAME" != "sms_test" ]]; then
    if [[ ! "$TEST_DB_NAME" =~ ^sms_test_[a-z]{1,16}$ ]]; then
        echo "Refusing to run: TEST_DB_NAME must be sms_test or sms_test_<letters>." >&2
        exit 1
    fi
    extra_db="$TEST_DB_NAME"
fi

owner_password="${SMS_OWNER_PASSWORD:-sms_owner_local}"
app_password="${SMS_APP_PASSWORD:-sms_app_local}"
psql_args=(-X -v ON_ERROR_STOP=1 -q)
[[ -n "${SMS_DB_SUPERUSER:-}" ]] && psql_args+=(-U "$SMS_DB_SUPERUSER")
[[ -n "${SMS_DB_HOST:-}" ]] && psql_args+=(-h "$SMS_DB_HOST")
[[ -n "${SMS_DB_PORT:-}" ]] && psql_args+=(-p "$SMS_DB_PORT")

psql "${psql_args[@]}" -d postgres \
    -v owner_password="$owner_password" -v app_password="$app_password" \
    -f database/sql/create_roles.sql

# Each database: created if missing, then owned and granted.
setup_database() {
    local db="$1"

    psql "${psql_args[@]}" -d postgres -v db="$db" <<'SQL'
select format('create database %I owner sms_owner', :'db')
where not exists (select from pg_database where datname = :'db') \gexec
SQL

    # Per-database setup: ownership, connect rights, and default privileges so
    # every table sms_owner creates later is usable by sms_app.
    psql "${psql_args[@]}" -d "$db" -v db="$db" <<'SQL'
alter database :"db" owner to sms_owner;
revoke all on database :"db" from public;
grant connect on database :"db" to sms_app;
grant connect, temporary on database :"db" to sms_owner;
grant usage on schema public to sms_app;
-- ALTER FUNCTION ... OWNER TO sms_definer needs the new owner to hold CREATE on the schema.
grant usage, create on schema public to sms_definer;
alter default privileges for role sms_owner in schema public
    grant select, insert, update, delete on tables to sms_app;
alter default privileges for role sms_owner in schema public
    grant usage on sequences to sms_app;
SQL
}

for db in sms sms_test; do
    setup_database "$db"
done

if [[ -n "$extra_db" ]]; then
    setup_database "$extra_db"
fi

echo "Roles sms_owner / sms_app / sms_definer and databases sms / sms_test${extra_db:+ / $extra_db} are ready."
