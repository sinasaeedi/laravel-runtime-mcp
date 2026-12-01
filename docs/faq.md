# FAQ

## Why no Tinker tool?

A code execution tool runs the agent's code with all of the app's rights, so no other layer could hold: one prompt
injection would become code on your server. The package never ships one. The real need, a replay of app logic on real
data, is met with a restored backup on a local machine and Boost: see [Replay on real data](replay-on-real-data.md).

## Why no SQL parsing?

The query runner does not parse SQL, check leading keywords or keep a list of blocked functions. A PHP parser for
PostgreSQL is weak, a leading-keyword check is easy to bypass (`WITH x AS (DELETE …) SELECT …`), and a function
blocklist gives false confidence. The prepared statement, the read-only transaction, the timeout, the session reset
and the database role stop every known bypass, whatever the SQL says. See [The read-only role](read-only-role.md#how-a-query-runs).

## Why is my `tools/list` empty?

Default deny: a tool with no Gate is hidden and refused. Define a Gate per tool, `runtime-mcp.<tool name>`, for the key
you connect with. See [Auth and Gates](auth-and-gates.md#gates). Also check that the plugin of the tool is on, and run
`php artisan runtime-mcp:doctor`. A Gate typed only `User` denies every unlinked key: type it `Principal|User`.

## Why `unavailable` and not empty?

An agent trusts an empty result and draws a wrong conclusion from it. So a tool that could not look (a missing file, a
channel with no file, a timeout, a missing table, a denied call) answers `unavailable` with a note that says why.
`empty` means the tool looked everywhere it should and found nothing.

## Does my data leave my servers?

Yes: to your LLM vendor, through the agent. The package code sends nothing anywhere (no telemetry, no update check, no
outbound call; a test enforces it), but the agent sends every tool result to its LLM vendor. Check that your contract
with the vendor allows this data.

Columns in `masked_columns` never reach the vendor through the database tools, because the read-only role cannot read
them. A value that your app wrote into a log line or an exception message is not a column: the logs and failed-job
tools show it, redacted only when it matches a known secret format. In a relaxed environment (`local` and `testing` by
default), an unset `database.connection`, or one that names the default connection, is only a warning, and the tools
that read the database then use the default connection, so the column grants and `masked_columns` do not apply there.

See the [threat model](threat-model.md#data-that-goes-to-the-llm-vendor).

## Can I use it on staging only?

Yes. Each server has its own `.env`: set `RUNTIME_MCP_ENABLED=true` only on the servers you want, and add only those
servers to your client. Staging is strict by default, like production, because it often holds real data. See
[Environments](environments.md).

## MySQL or MariaDB and `EXPLAIN`?

Not supported on MySQL or MariaDB in v1.0.0. On those servers `db_query` runs SELECT-style queries only: a statement
that the package cannot wrap in its row limit (for example `EXPLAIN` or `SHOW`) is refused, because a query hint or
`SET STATEMENT` outside the row limit could override the statement timeout. On PostgreSQL, `EXPLAIN` and `SHOW` work.

## Which databases are supported?

PostgreSQL, MySQL and MariaDB, in the versions the [README](../README.md#requirements) lists (CI tests each one).
The read-only role needs one of the three. On a SQLite app (Laravel's default), `install` prints no SQL: turn off the
`models`, `database` and `queue` plugins, or move the app.

## Does it work with Octane?

The package keeps no static request state, binds the principal as a scoped binding, and resets the database session
after each call. CI runs a real Octane worker in the test process; see
[What is not proven by CI](threat-model.md#what-is-not-proven-by-ci).

## Logs in Docker or Kubernetes?

Only the answering container's files are read. Use a shared log volume in every container, or a database or Redis log
channel. See [Logs](logs.md#supported-setups).

## Does it change my own `laravel/mcp` servers?

No. Your own MCP servers stay as they are, and their tokens do not open this endpoint. To run one of your official
tools behind this package's limits, see [Wrapped tools](wrapped-tools.md).
