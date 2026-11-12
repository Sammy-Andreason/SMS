-- Run by bin/setup-db.sh as a Postgres superuser, connected to the maintenance
-- database. Re-runnable: roles are created only if missing, attributes and
-- passwords are always re-applied.
--
-- Variables (psql -v): owner_password, app_password
--
-- Three roles exist in the system:
--   sms_owner  owns the schema, runs migrations. LOGIN, not superuser. CREATEDB so
--              parallel test processes can clone the sms_test template database.
--   sms_app    what the web app, the queue and the tests connect as. Subject to
--              row-level security: NOBYPASSRLS, owns nothing.
--   sms_ops    BYPASSRLS, for backups only. Created in Stage 1A on the server and
--              never present in the app's environment, so it is not created here.

select 'create role sms_owner login' where not exists (select from pg_roles where rolname = 'sms_owner') \gexec
select 'create role sms_app login' where not exists (select from pg_roles where rolname = 'sms_app') \gexec

alter role sms_owner login nosuperuser nobypassrls createdb nocreaterole password :'owner_password';
alter role sms_app login nosuperuser nobypassrls nocreatedb nocreaterole password :'app_password';
