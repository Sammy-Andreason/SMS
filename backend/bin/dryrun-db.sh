#!/usr/bin/env bash
# The pilot dry run's scratch database (C16): makes, or with --drop removes, a database named sms_dryrun_<something>,
# owned and granted as bin/setup-db.sh does sms. Any other name (sms and sms_test above all) is refused before
# anything runs. Run as the Postgres superuser (as bin/setup-db.sh is: SMS_DB_SUPERUSER / SMS_DB_HOST / SMS_DB_PORT).
#
#     bin/dryrun-db.sh sms_dryrun_2027_03          # create it, with the grants
#     bin/dryrun-db.sh sms_dryrun_2027_03 --drop   # drop it (and every session on it)
set -euo pipefail

db="${1:-}"
action="${2:-create}"

if [[ ! "$db" =~ ^sms_dryrun_[a-z0-9_]+$ ]]; then
    echo "bin/dryrun-db.sh makes or drops only a database named sms_dryrun_<letters, digits, _>, not [${db}]." >&2
    exit 2
fi
if [[ "$action" != create && "$action" != --drop ]]; then
    echo "Usage: bin/dryrun-db.sh sms_dryrun_<name> [--drop]" >&2
    exit 2
fi

psql_args=(-X -v ON_ERROR_STOP=1 -q)
[[ -n "${SMS_DB_SUPERUSER:-}" ]] && psql_args+=(-U "$SMS_DB_SUPERUSER")
[[ -n "${SMS_DB_HOST:-}" ]] && psql_args+=(-h "$SMS_DB_HOST")
[[ -n "${SMS_DB_PORT:-}" ]] && psql_args+=(-p "$SMS_DB_PORT")

if [[ "$action" == --drop ]]; then
    psql "${psql_args[@]}" -d postgres -v db="$db" <<'SQL'
select format('drop database %I with (force)', :'db')
where exists (select from pg_database where datname = :'db') \gexec
SQL
    echo "Dropped ${db} (if it was there)."
    exit 0
fi

psql "${psql_args[@]}" -d postgres -v db="$db" <<'SQL'
select format('create database %I owner sms_owner', :'db')
where not exists (select from pg_database where datname = :'db') \gexec
SQL

# The grants and default privileges bin/setup-db.sh gives sms, so sms_app can use what sms_owner migrates.
psql "${psql_args[@]}" -d "$db" -v db="$db" <<'SQL'
alter database :"db" owner to sms_owner;
revoke all on database :"db" from public;
grant connect on database :"db" to sms_app;
grant connect, temporary on database :"db" to sms_owner;
grant usage on schema public to sms_app;
grant usage, create on schema public to sms_definer;
alter default privileges for role sms_owner in schema public
    grant select, insert, update, delete on tables to sms_app;
alter default privileges for role sms_owner in schema public
    grant usage on sequences to sms_app;
SQL

echo "${db} is ready. Next: APP_ENV=dryrun php artisan migrate --database=pgsql_owner --force"
