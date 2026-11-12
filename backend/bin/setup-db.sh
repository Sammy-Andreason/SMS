#!/usr/bin/env bash
# Creates the Postgres roles and the sms / sms_test databases. Safe to re-run.
#
# Run as a Postgres superuser (defaults to the current OS user; override with
# PGUSER / PGHOST / PGPORT). Passwords default to the local-dev values in
# .env.example; override with SMS_OWNER_PASSWORD / SMS_APP_PASSWORD.
set -euo pipefail

cd "$(dirname "$0")/.."

owner_password="${SMS_OWNER_PASSWORD:-sms_owner_local}"
app_password="${SMS_APP_PASSWORD:-sms_app_local}"
psql_args=(-X -v ON_ERROR_STOP=1 -q)

psql "${psql_args[@]}" -d postgres \
    -v owner_password="$owner_password" -v app_password="$app_password" \
    -f database/sql/create_roles.sql

for db in sms sms_test; do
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
done

echo "Roles sms_owner / sms_app / sms_definer and databases sms / sms_test are ready."
