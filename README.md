# Laravel Runtime MCP

A safe, read-only MCP server for your running Laravel app — on dev, staging and production. The server enforces the
limits, not the agent.

![An agent finds why invoice jobs failed: queue_failed_jobs_summary, then queue_failed_job_show, then logs_search](docs/assets/failed-jobs.gif)

**Today, your agent is safe on your servers only if it behaves. With this package, the server enforces the limits.**

An AI agent (Claude Code, Cursor, Codex and others) connects to your running app and asks "Why did the invoice jobs fail
last night?" or "Show the last 50 errors for the checkout flow." The package answers from the app's own database,
queues and logs, inside the app, with the app's own Gates and Policies.

Boost knows your code. Runtime MCP knows your running app.

## Why is this safe?

- **A read-only database role with column grants.** The database tools use a separate connection whose user can only
  `SELECT`, and only the columns you allow. A column in `masked_columns` is unreadable in every SQL form, because the
  database refuses it. `php artisan runtime-mcp:doctor` checks the role's privileges directly.
  ([threat model](docs/threat-model.md#data-leak), [tests](tests/Security/README.md#required-security-tests))
- **A read-only transaction around app code.** Every read tool runs inside a read-only transaction that always rolls
  back, so an accidental write from an observer, an accessor or your own tool fails, on the default connection and on
  each connection you list in `read_only_transactions.connections`.
  ([threat model](docs/threat-model.md#data-change-through-app-code), [tests](tests/Security/README.md#required-security-tests))
- **Every call goes through one pipeline.** Default-deny Gates, rate limits, redaction of known secret formats, an
  output size cap and an audit entry, for every tool call, also for each call inside `execute_tools` (the optional tool
  catalog). A tool with no Gate is hidden and refused.
  ([threat model](docs/threat-model.md#unauthorized-access-including-dns-rebinding), [tests](tests/Security/README.md#definition-of-done))
- **Fail closed.** A bad or missing security setting turns the endpoint off. It never falls back to an open state.
  One exception: in a relaxed environment (`local` and `testing` by default), an unset `database.connection`, or one
  that names the default connection, is only a warning, and the tools that read the database then use the default
  connection, so the column grants and `masked_columns` do not apply there.
  ([threat model](docs/threat-model.md#unauthorized-access-including-dns-rebinding), [tests](tests/Security/README.md#required-security-tests))
- **No outbound calls from the package.** The package code sends nothing anywhere: no telemetry, no update check. A
  test enforces it. Your agent still sends every result to its LLM vendor (see below).
  ([threat model](docs/threat-model.md#data-that-goes-to-the-llm-vendor), [tests](tests/Security/README.md#definition-of-done))

Every control has a test: see the [security test inventory](tests/Security/README.md), and what CI does not prove in
[its last section](tests/Security/README.md#what-is-not-proven-by-ci).

## What this does not protect against

- **Every tool result goes to your agent's LLM vendor.** Check that your contract with the vendor allows this data.
  Columns in `masked_columns` never reach the vendor through the database tools, because the read-only role cannot
  read them. A value that your app wrote into a log line or an exception message is not a column: the logs and
  failed-job tools show it, redacted only when it matches a known secret format.
- **The agent's other tools.** After a prompt injection, the agent's web fetch, email, chat or git push tools can send
  data out. Use a separate agent profile without outbound tools for production sessions.
- **Custom tools that call external systems.** The package cannot check that an external call only reads. The tier of
  your own tool is your claim.
- **Writes outside the database.** The read-only transaction blocks database writes on the default connection and on
  each connection you list in `read_only_transactions.connections`. It does not block queue pushes to Redis, cache
  writes to Redis, file writes, or outbound HTTP or SOAP calls from app code. A write through any other database
  connection is not blocked either. The transaction stops accidental writes: app code that turns read-only off,
  reconnects, or opens its own database connection can still write.
- **One huge value.** The row limit bounds the number of rows, not the size of one value. A single huge value in one
  row is bounded by the database and PHP's `memory_limit`.
- **On MySQL and MariaDB, `db_query` runs SELECT-style queries only.** A statement that the package cannot wrap in its
  row limit (for example `EXPLAIN` or `SHOW`) is refused. On PostgreSQL, `EXPLAIN` and `SHOW` work.
- **On MariaDB, put a `LIMIT` inside an ordered query.** Without it, MariaDB can lose the order of the rows.

## Quick start

Install the package in your Laravel app:

```bash
composer require sinasaeedi/laravel-runtime-mcp
```

Before v1.0.0: `composer require sinasaeedi/laravel-runtime-mcp:^1.0@beta`. A stock Laravel app accepts only stable
versions, so the plain command finds no beta.

Run the installer on the server, as the user that runs your app:

```bash
php artisan runtime-mcp:install
```

It publishes `config/runtime-mcp.php` and prints the SQL for a read-only role, for your database driver:

```text
Step 2 of 5: the read-only role

-- runtime-mcp:install role SQL begins
-- Runtime MCP read-only role for MyApp (staging).
CREATE ROLE "runtime_mcp_ro" LOGIN PASSWORD 'CHANGE_ME'
 NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;
GRANT CONNECT ON DATABASE "myapp" TO "runtime_mcp_ro";
GRANT USAGE ON SCHEMA "public" TO "runtime_mcp_ro";
GRANT SELECT ON TABLE "public"."failed_jobs" TO "runtime_mcp_ro";
GRANT SELECT ON TABLE "public"."migrations" TO "runtime_mcp_ro";
GRANT SELECT ("id", "name", "email", "email_verified_at", "created_at", "updated_at") ON TABLE "public"."users" TO "runtime_mcp_ro";
-- No grant (denied_tables): "public"."cache", "public"."cache_locks", "public"."job_batches", "public"."jobs", "public"."password_reset_tokens", "public"."sessions"
-- Masked columns (not granted): "public"."users"."password", "public"."users"."remember_token"
-- New tables get NO grant automatically. Add a GRANT when you add a table.
-- runtime-mcp:install role SQL ends
```

Then it prints a `runtime_mcp` connection for `config/database.php`, the `.env` lines, and the first developer's key:

```text
Step 3 of 5: the first key

 Key for "sina" on MyApp (staging) — shown once. Store it in your MCP client or password manager.

 rmcp_…

 1. Set this in the staging server's .env (the server keeps only the hash):

 RUNTIME_MCP_API_KEYS=sina:<sha256 of the key>

 2. Add the server to Claude Code:

 claude mcp add --transport http myapp-staging https://staging.example.com/mcp --header "Authorization: Bearer rmcp_…"
```

Then, on the server:

1. Run the SQL as the database owner, with a strong password in place of `CHANGE_ME`.
2. Add the `runtime_mcp` connection to `config/database.php`, and the printed lines to the server's `.env`, with
   `RUNTIME_MCP_ENABLED=true` and the `RUNTIME_MCP_API_KEYS` value.
3. Define a Gate for each tool the key may use. Every tool is denied until a Gate allows it:

   ```php
   // app/Providers/AppServiceProvider.php, in boot()
   use App\Models\User;
   use Illuminate\Support\Facades\Gate;
   use SinaSaeedi\RuntimeMcp\Principal;

   Gate::define('runtime-mcp.queue_failed_jobs_summary', fn (Principal|User $who) => $who instanceof Principal && $who->name === 'sina');
   ```

4. Run `php artisan runtime-mcp:doctor`. It must pass before you connect an agent:

   ```text
    Runtime MCP doctor — MyApp (staging), strict, package …

    ✓ Endpoint .. RUNTIME_MCP_ENABLED is true.
    ✓ Boot rules .. Every boot rule passes.
    ✓ Read-only role .. No write privilege on any table.
    ✓ Read-only role .. No superuser rights.
    ✓ Read-only role .. No masked column and no denied table is readable.
    …

    INFO Every check passes.
   ```

   Run it in your deploy script too: it exits with code 1 on a failure.

5. On your own machine, run the `claude mcp add` command that the installer printed.

A new developer later: `php artisan runtime-mcp:key <name>` prints a new key and the same client command.

## Tools

Each tool's ability is the Gate name you define. A `read_sensitive` tool can return personal data, so give it only to
the people who need it.

<!-- tools:start -->
| Tool | Plugin | Tier | Ability | What it returns | Since |
|---|---|---|---|---|---|
| `app_info` | core | `read` | `runtime-mcp.app_info` | App name, environment, versions, driver names, debug and cache flags, enabled plugins. Never `.env` values, URLs or credentials. | v1.0.0 |
| `model_show` | models | `read_sensitive` | `runtime-mcp.model_show` | One record of an allow-listed model, with casts applied, `$hidden` removed and only readable columns, plus up to 50 records of each allowed relation. | v1.0.0 |
| `db_schema` | database | `read` | `runtime-mcp.db_schema` | The tables the read-only role can read; for one table, its columns (each marked readable or not), indexes and foreign keys. | v1.0.0 |
| `db_query` | database | `read_sensitive` | `runtime-mcp.db_query` | The rows of your SQL, run read-only with a statement timeout and at most `max_rows` rows. | v1.0.0 |
| `queue_overview` | queue | `read` | `runtime-mcp.queue_overview` | The size of each watched queue. | v1.0.0 |
| `queue_failed_jobs_list` | queue | `read` | `runtime-mcp.queue_failed_jobs_list` | Failed jobs: ID, job class, queue, connection, failed at, and the first line of the exception. | v1.0.0 |
| `queue_failed_jobs_summary` | queue | `read` | `runtime-mcp.queue_failed_jobs_summary` | Failed-job counts by job class and by exception class. | v1.0.0 |
| `queue_failed_job_show` | queue | `read_sensitive` | `runtime-mcp.queue_failed_job_show` | One failed job: the full exception and stack trace, redacted. The job's data is replaced by `[redacted:payload]`. | v1.0.0 |
| `logs_search` | logs | `read_sensitive` | `runtime-mcp.logs_search` | Log entries by channel, level, time and text, redacted. | v1.0.0 |
| `logs_recent_errors` | logs | `read_sensitive` | `runtime-mcp.logs_recent_errors` | Recent errors grouped by cause, with counts, first and last seen, and one redacted sample. | v1.0.0 |
<!-- tools:end -->

Every result has the same envelope: `environment`, `status` (`ok`, `empty`, `partial` or `unavailable`), `note`,
`truncated` and `data`. A tool that could not look says `unavailable` and why, never an empty result. The envelope is
capped at 100,000 bytes by default (`output.max_bytes`).

## Many environments

Add one MCP server per environment to your client, for example `myapp-staging` and `myapp-production`. Each server has
its own `.env`, keys and audit log, so a key made for staging does not work on production, unless you add its hash
there too. The agent always knows where it is:
the server name, the server instructions and every result name the environment.

Every environment is strict unless you list it in `environments.relaxed` (default: `local` and `testing`). Staging
often holds real data, so it is strict by default.

## Prompts

The package ships four investigation playbooks as MCP prompts. Claude Code lists them when you type `/`, and you can
run one as `/mcp__myapp-production__investigate_failed_jobs`. A prompt holds no app data; it only tells the agent which
tools to call. A prompt shows only when your Gates allow every tool it needs.

<!-- prompts:start -->
| Prompt | Plugin | Tools it needs |
|---|---|---|
| `health_check` | core | `app_info`, `queue_overview` |
| `explain_record` | models | `model_show` |
| `investigate_failed_jobs` | queue | `queue_failed_jobs_summary`, `queue_failed_jobs_list`, `queue_failed_job_show` |
| `triage_recent_errors` | logs | `logs_recent_errors`, `logs_search` |
<!-- prompts:end -->

## Auth

- **API keys** (the default): each key lives in each server's `.env`, as a hash. `php artisan runtime-mcp:key <name>`
  makes one. To revoke it, remove its pair from `.env` and redeploy (run `php artisan config:cache` again if you cache
  your config).
- **Sanctum tokens**: with `auth.driver` set to `sanctum`, tokens live in each server's database, so you add and revoke
  developers without a deploy. `php artisan runtime-mcp:token <email>` makes one. A Sanctum token needs the
  `runtime-mcp` ability; a `*` token does not work, and a browser session cookie never does.

## Already use `laravel/mcp`?

Your own MCP servers stay as they are, and their tokens do not open this endpoint. To run one of your official
`laravel/mcp` tools on a server behind this package's limits, list it in `wrapped_tools`. See [the docs](docs/).

## How it compares

<!-- comparison:start -->
| | Where it runs | What it can read | Who hosts it | Price | How read-only is enforced | License |
|---|---|---|---|---|---|---|
| **Runtime MCP** (this package) | Inside your Laravel app, on dev, staging and production | The app's database through a read-only role, queues and failed jobs, log files, allow-listed model records, app facts | You | Free | By the server: a read-only database role with column grants, a read-only transaction around app code, default-deny Gates | MIT |
| [`laravel/mcp`](https://laravel.com/docs/13.x/mcp) | Inside your Laravel app | What the tools you write read | You | — | By the code of each tool you write; the `IsReadOnly` annotation is a hint to the client | MIT |
| [Laravel Nightwatch MCP](https://nightwatch.laravel.com/docs/mcp-server) | A remote server, `https://nightwatch.laravel.com/mcp` | Nightwatch data: applications, issues, stack traces, occurrence statistics | Nightwatch (fully managed) | Nightwatch plans, from a free plan; the pricing page does not name the MCP server | Not read-only: it can update an issue's status and add comments, logged in the issue history | — |
| [Laravel Boost](https://laravel.com/docs/13.x/boost) | Your machine, for local development (installed with `--dev`) | Database connections, schema and queries, log entries and the last error, browser logs, Laravel docs search | You | — | — | MIT |
| [`lucianotonet/laravel-telescope-mcp`](https://github.com/lucianotonet/laravel-telescope-mcp) | Inside your Laravel app (installed with `--dev`), over STDIO or HTTP | Telescope entries (19 tools: requests, queries, exceptions, logs, jobs, mail and more) | You | — | —; one tool (Prune) removes old Telescope entries, and the HTTP endpoint has no auth by default | MIT |
| [`skylence/laravel-telescope-mcp`](https://github.com/skylence-org/laravel-telescope-mcp) | Inside your Laravel app, over STDIO or HTTP | Telescope entries: overview, requests, queries, exceptions, jobs, cache, logs | You | — | — | MIT |
<!-- comparison:end -->

As of 2026-12-09. "—" means the product's own pages do not say. Sources:
[laravel/mcp docs](https://laravel.com/docs/13.x/mcp),
[laravel/mcp repository](https://github.com/laravel/mcp),
[Nightwatch MCP server](https://nightwatch.laravel.com/docs/mcp-server),
[Nightwatch pricing](https://laravel.com/nightwatch/pricing),
[Boost docs](https://laravel.com/docs/13.x/boost),
[Boost repository](https://github.com/laravel/boost),
[lucianotonet/laravel-telescope-mcp](https://github.com/lucianotonet/laravel-telescope-mcp),
[skylence/laravel-telescope-mcp](https://github.com/skylence-org/laravel-telescope-mcp).

The tools work together. Boost gives your agent code context while you build the app on your machine. Nightwatch is
hosted monitoring with issues and traces across your apps. The Telescope MCP packages expose Telescope's detailed debug
data. Runtime MCP answers questions about a running app on a deployed server, under the server's own limits.

## Requirements

<!-- requirements:start -->
- PHP 8.2, 8.3, 8.4 and 8.5 (Laravel 13 needs PHP 8.3 or later)
- Laravel 12 (from 12.77.0) and 13 (from 13.46.0)
- PostgreSQL 17, MySQL 8.4, MariaDB 10.11 and 11.4
<!-- requirements:end -->

These are the versions CI tests on every change.

## Roadmap

Planned, not in this release: Activity Log, more core and database diagnostics, stored files, Horizon, Pulse, Pennant,
Filament, Spatie Settings, Spatie Permission, Telescope, a Passport auth driver, a write tier where every write needs a
human approval, Octane, Spatie Health and Spatie Backup.

## Links

- [Documentation](docs/)
- [Threat model](docs/threat-model.md)
- [Security policy](SECURITY.md)
- [Changelog](CHANGELOG.md)
- [License (MIT)](LICENSE)
