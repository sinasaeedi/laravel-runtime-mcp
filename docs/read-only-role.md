# The read-only role

The database tools (`db_schema`, `db_query`), `model_show` and the failed-job tools use a separate **read-only
connection**, `database.connection` (`RUNTIME_MCP_DB_CONNECTION`). Its database user can only `SELECT`, and only the
tables and columns you allow. The database itself enforces this, in every SQL form.

## Why column grants

The grants are the column mask and the table denylist:

- **No grant at all** on a table in `database.denied_tables`.
- **Column grants** on a table that has a column matching `database.masked_columns`, for example
  `GRANT SELECT (id, name, email) ON users TO runtime_mcp_ro`. Then a masked column is unreadable in every SQL form:
  `SELECT *`, `row_to_json`, `to_jsonb`, a whole-row reference, a view, a subquery.
- A grant on every other table.

With column grants, `SELECT *` fails on a table with a masked column. `db_query` turns that error into a clear note:
"Table `users` has columns that you cannot read. Select columns by name. Readable columns: …".

`masked_columns` and the grants are the only way to hide a column. The package does not mask SQL results again, and
it has no separate PII list. To hide a PII column from the agent, add it to `masked_columns` and run the new SQL. If
your team needs it for debugging (for example a sender's email address), leave it out.

## The SQL

`php artisan runtime-mcp:install` prints the SQL for your database driver, from your current schema (see
[Install](install.md) for a full example). Review it, set a strong password in place of `CHANGE_ME`, and run it as the
database owner or a superuser.

On **PostgreSQL** it creates a login role (`NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`),
grants `CONNECT` on the database and `USAGE` on each schema, then the table and column grants:

```sql
CREATE ROLE "runtime_mcp_ro" LOGIN PASSWORD 'CHANGE_ME'
 NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;
GRANT CONNECT ON DATABASE "myapp" TO "runtime_mcp_ro";
GRANT USAGE ON SCHEMA "public" TO "runtime_mcp_ro";
GRANT SELECT ON TABLE "public"."failed_jobs" TO "runtime_mcp_ro";
GRANT SELECT ("id", "name", "email", "email_verified_at", "created_at", "updated_at") ON TABLE "public"."users" TO "runtime_mcp_ro";
```

On **MySQL and MariaDB** it creates a user and the same table and column grants (MySQL and MariaDB have no `CONNECT`
or schema `USAGE` grant: `CREATE USER` gives `USAGE`, which is no privilege):

```sql
CREATE USER 'runtime_mcp_ro'@'%' IDENTIFIED BY 'CHANGE_ME';
GRANT SELECT ON `myapp`.`failed_jobs` TO 'runtime_mcp_ro'@'%';
GRANT SELECT (`id`, `name`, `email`, `email_verified_at`, `created_at`, `updated_at`) ON `myapp`.`users` TO 'runtime_mcp_ro'@'%';
```

- The MySQL user name can have at most 32 characters. Narrow the host from `%` when you can
  (`php artisan runtime-mcp:install --host=10.0.%`). On PostgreSQL, limit hosts in `pg_hba.conf`.
- With a table prefix, list `denied_tables` without the prefix (`sessions`); the package also matches `app_sessions`,
  also for `queue.failed.table`.

**No default privileges.** The SQL never contains `ALTER DEFAULT PRIVILEGES … GRANT SELECT ON TABLES`. A new table
needs a new grant, so nobody reads a new sensitive column by accident.

**After a migration** that adds a table or a column, re-run `php artisan runtime-mcp:install` to get the SQL for the
current schema, and run the new grants. `doctor` tells you when you need to: it catches drift, for example a new
`orders.api_token` column that a table-level grant would make readable.

**Views are never granted**, because a PostgreSQL view reads with its owner's rights. **Partitions** of a PostgreSQL
partitioned table get no grant of their own: read them through the parent table.

## The default `denied_tables`

The eight defaults: `password_reset_tokens`, `personal_access_tokens`, `sessions`, `oauth_access_tokens`, and `jobs`,
`job_batches`, `cache`, `cache_locks`, whose rows hold serialized job data and cached values.

`failed_jobs` is readable, because the failed-job tools need it. Those tools mask its payloads, but `db_query` can read
the raw column: add a column grant without `payload` if that matters to you. Without `payload`, the failed-job tools
show no job class and cannot filter by it.

The read-only connection must reach the database that `queue.failed.database` names (a replica keeps its name), with
the same `timezone` setting.

## What `doctor` checks

`php artisan runtime-mcp:doctor` checks the role's privileges **directly**, as the read-only connection (a sample write
proves little):

1. **No write privilege** (INSERT, UPDATE, DELETE, TRUNCATE) on any table. PostgreSQL: `has_table_privilege()`, also
   `MAINTAIN` on PostgreSQL 17 and later, because a read-only transaction does not stop its `REINDEX` or `LOCK TABLE …
   IN ACCESS EXCLUSIVE MODE`. MySQL and MariaDB: `SHOW GRANTS`, as an allow-list: the read-only user may hold only
   `USAGE`, `SELECT` and `SHOW VIEW`. A privilege the grant parser cannot read fails too.
2. **No superuser rights.** PostgreSQL: not `rolsuper`, no `rolbypassrls`. MySQL: no `SUPER`, no `FILE`.
3. **No readable masked column and no readable denied table.** PostgreSQL: `has_column_privilege()`. MySQL:
   `information_schema.column_privileges`. On MySQL, a `SELECT` that reaches another database of the server fails
   too: a qualified name would read it.

- On PostgreSQL, a role granted to the read-only role counts, also with `NOINHERIT`, and `PUBLIC` counts. The
  read-only role must not own a table.
- On MySQL and MariaDB, DDL is not stopped by a read-only transaction, so the role must hold no more than `SELECT`:
  keep it SELECT-only.
- In `local` and `testing`, a privilege failure is a warning (exit 0); in a strict environment it fails (exit 1).
- The fix lines are SQL to review and run; `doctor` never runs them.

**Limits of the check:** a view that renames a masked column is not caught. MySQL's `mandatory_roles` must stay empty
on a server with a read-only user.

## The read-only connection

`install` prints the `runtime_mcp` connection for `config/database.php` (see [Install](install.md#the-connection-it-prints)).
Then:

- **Never persistent.** Do not set `PDO::ATTR_PERSISTENT` on the read-only connection. A disconnect does not end a
  persistent session, so a lock or a variable from one query would reach the next. The package refuses every query on
  a persistent connection, and `doctor` fails.
- **One host.** Point the read-only connection at a read replica with `host`. With `read` and `write` keys every query
  uses the write host, because it runs in a transaction. `doctor` warns.
- **A pooler only in session mode.** A pooler such as PgBouncer or ProxySQL in front of the read-only connection must
  use session pooling. In transaction pooling, the `DISCARD ALL` after the rollback can run on another server session,
  so a session lock or setting can stay on the pooled one. The package cannot detect a pooler in general. On Laravel
  13, `install` warns when your default connection marks one (`pooled` or `direct`), and `doctor` warns when the
  read-only connection does; point the read-only connection at the direct host.
- **Session settings on the role.** After each call the package runs `DISCARD ALL` on PostgreSQL, which resets the
  session to the role's defaults. Set a custom `search_path` or `timezone` on the role
  (`ALTER ROLE runtime_mcp_ro SET search_path = app, public`), not only in the Laravel connection config.
- **Strict environments** never run a package query on the default connection, even when no plugin that requires
  the read-only connection is on.

**The relaxed fallback.** In a relaxed environment (`local` and `testing` by default), an unset `database.connection`,
or one that names the default connection, is only a warning, and the tools that read the database then use the
default connection, so the column grants and `masked_columns` do not apply there.

## How a query runs

Every `db_query` query, and the package's own catalog queries:

| Layer | What it stops |
|---|---|
| A native prepared statement | a second statement in one call (stacked statements fail at the driver) |
| A read-only transaction (`SET TRANSACTION READ ONLY`, after `BEGIN` on PostgreSQL and before `START TRANSACTION` on MySQL and MariaDB) | a data-modifying CTE, `EXPLAIN ANALYZE` of a write, a function that writes, also with definer rights |
| The statement timeout (`SET LOCAL statement_timeout` on PostgreSQL; `max_execution_time` on MySQL and `max_statement_time` on MariaDB, reset after the call) | a slow query, `pg_sleep()` |
| A session reset after each call (`DISCARD ALL` on PostgreSQL, a disconnect on MySQL) | an advisory lock or a session setting that would survive into the next call |
| The read-only role | a plain write, and any read of a masked column or a denied table |

The package does not parse SQL. A blocklist is easy to bypass; these layers do not depend on what the SQL says. On
MySQL and MariaDB the read-only role is what stops a plain write; keep the role SELECT-only (`doctor` checks it).

## The `SECURITY DEFINER` limit

PostgreSQL lets every role call functions by default. A `SECURITY DEFINER` function that returns a masked column runs
with its owner's rights, so the read-only role can call it. Review such functions, or revoke `EXECUTE` on them from
`PUBLIC`.
