# Doctor

`php artisan runtime-mcp:doctor` checks the config, the read-only role and the plugins, and prints one report. **It
reads; it never changes anything.** It never calls out of the server.

```text
 Runtime MCP doctor — MyApp (staging), strict, package …

 ✓ Endpoint .. RUNTIME_MCP_ENABLED is true.
 ✓ Boot rules .. Every boot rule passes.
 ✓ Sanctum .. Not used: auth.driver is not `sanctum`.
 ✓ Linked users .. No key is linked to a user.
 ✓ STDIO principal RUNTIME_MCP_STDIO_PRINCIPAL is not set, so the STDIO server does not start.
 ✓ Route .. The MCP route is `/mcp`.
 ✓ Allowed hosts .. 1 host is allowed (the host of APP_URL).
 ✓ Allowed origins No browser origin is allowed. Clients without an Origin header are not affected.
 ✓ Redaction patterns .. The built-in patterns apply.
 ✓ Mask lists .. masked_columns and denied_tables are lists of names.
 ✓ Read-only role .. No write privilege on any table.
 ✓ Read-only role .. No superuser rights.
 ✓ Read-only role .. No masked column and no denied table is readable.
 ✓ Plugins .. Active: core, models, database, queue, logs.
 ✓ Audit log .. Channel `runtime-mcp` writes to storage/logs.
 ✓ Statement timeout .. Statements time out after 5000 ms.
 ✓ Read-only transactions Read tools run in a read-only transaction on 1 connection.
 ✓ Read-only connection The read-only connection is not persistent and has one host.
 ✓ Limits 120 calls per minute per key; db_query 60 calls per minute; results at most 100000 bytes.
 ✓ Catalog .. The catalog is off: tools/list shows every tool.
 ✓ Models .. No model is allow-listed.
 ✓ Queues .. queue_overview watches 1 queue(s) on: `database`.
 ✓ Failed jobs The failed-job tools read table `failed_jobs` on the read-only connection.
 ✓ Logs logs_search reads `stack`; the read budget is 200000 bytes per call.

 INFO Every check passes.
```

The first line names the app, the environment, strict or relaxed, and the package version. Each line is a Pass (`✓`), a Warn (`!`) or a Fail (`✗`). A Warn or a Fail is followed by a line that starts with
`→` and says what to do.

## Exit codes

- **Every failure exits 1, in every environment**, also while `RUNTIME_MCP_ENABLED` is false.
- A failed privilege check of the read-only role is a warning in a relaxed environment (`local` and `testing` by
  default): it exits 0 there. In a strict environment it fails.
- Warnings alone exit 0.

## In a deploy script

Run it before the release is switched live, as the user that runs your app (the web-server user):

```bash
php artisan runtime-mcp:doctor || exit 1
```

- Put any option after the command name: `php artisan -v runtime-mcp:doctor` is not seen as `doctor`, so a bad config
  stops it in a relaxed environment.
- Run it as the web-server user, or the audit-directory check can pass for the wrong user.
- Run it after every migration that adds a table or a column. In the deploy script, that happens on its own.
- In `local` and `testing`, a bad config throws at boot, and stops every artisan command except
  `runtime-mcp:doctor`. So `doctor` still prints its report there.

The output never shows a key, an email, a host or an origin; it names positions and counts, and it is passed
through the redaction engine.

## What it checks

The checks run in this order. The plugin checks (Models, Queues, Failed jobs, Logs) run only when their plugin is
active.

| Check | What it checks | A Fail or a Warn means |
|---|---|---|
| Endpoint | `RUNTIME_MCP_ENABLED` | Warn: the endpoint is off. The other checks still run. |
| Boot rules | every [boot rule](#boot-rules) | Fail: the rule's error, and the endpoint stays off. Warn: the rule's warning. |
| Sanctum | with `auth.driver = sanctum`: the user model can own tokens (`HasApiTokens`), the default guard's provider has a model, and `personal_access_tokens` is in `denied_tables` | Fail: every token is rejected. Warn: `laravel/sanctum` is not installed, or the token table is readable by the read-only role. |
| Linked users | each key in `auth.link_users` finds its user through the default guard's user provider | Fail: that key is rejected on every call. With Sanctum's guard as the default (`'provider' => null`), every linked key is rejected, and doctor says the user provider could not run. |
| STDIO principal | `RUNTIME_MCP_STDIO_PRINCIPAL` is a valid name and does not look like a key | Fail: the STDIO server does not start, or the name would write a key into every audit entry. |
| Route | `runtime-mcp.path` and `runtime-mcp.middleware` | Fail: the route is not registered (a wrong type of value keeps the endpoint off). |
| Allowed hosts | `allowed_hosts`, or the host of `APP_URL` | Fail: an entry is not `host` or `host:port`, or no host is allowed (an empty or scheme-less `APP_URL`), so every request is refused. |
| Allowed origins | `allowed_origins` | Fail: an entry is not `scheme://host[:port]`. Warn: `null` is listed. |
| Redaction patterns | `redaction.extra_patterns` | Fail: an entry is bad, so every tool call fails until it is fixed. |
| Mask lists | `masked_columns` and `denied_tables` are lists of names | Fail: a list is not a list. Warn: some entries are ignored. |
| Read-only role | the three privilege checks of [the read-only role](read-only-role.md#what-doctor-checks) | Fail (strict) or Warn (relaxed): the role can write, has superuser rights, or can read a masked column or a denied table. The fix lines are SQL to review and run; doctor never runs them. |
| Plugins | `runtime-mcp.plugins` | Warn: a key that this version does not know does nothing. |
| Audit log | the `runtime-mcp` channel, or your own channel of that name, and its directory | Fail: the channel is not defined, drops every entry, or cannot write, so tool results are withheld. Warn: the channel's `level` is above `info`, so it drops successful calls; a bad `audit.channel` or `audit.days`. |
| Statement timeout | `database.statement_timeout_ms`, 1 to 2147483647 | Fail: a bad value, so 5000 is used. |
| Read-only transactions | `database.default` and `read_only_transactions.connections` | Fail: an entry is not a connection, or its driver has no read-only transaction, so every tool call fails. |
| Read-only connection | the options of the read-only connection (config only: it opens no connection and prints no name or host) | Fail: `PDO::ATTR_PERSISTENT`, so every package query on it is refused. Warn: `read` and `write` hosts (every query uses the write host); a transaction pooler (`pooled` or `direct`, Laravel 13's marks). |
| Limits | `rate_limits.*`, `output.max_bytes` and the limiter store (`cache.limiter`, else `cache.default`) | Fail: a limit is not `attempts,minutes`; a bad `max_bytes`; the store has the `null` driver or is not in `cache.stores`, so every tool call is denied. Warn: the `array` driver in a strict environment, which counts per PHP process, so the limits do not hold under PHP-FPM or Octane. |
| Catalog | `catalog.enabled` and the cap in use | Fail: a value that is not `true` or `false`. Warn: the cap is small. See [Catalog](catalog.md). |
| Models | each entry of `runtime-mcp.models` and its relations | Fail: an entry or a relation that `model_show` leaves out, with the reason. Warn: a model or relation with its own `$connection`; an `encrypted` cast that neither `$hidden` nor `masked_columns` hides. |
| Queues | `queue.names` | Warn: an entry that `queue_overview` reports as unavailable; a watched `sqs` connection. |
| Failed jobs | where the failed jobs are stored | Warn: the read-only connection and `queue.failed.database` name different databases; DynamoDB; not stored. |
| Logs | `logs.channels` and `logs.max_bytes` | Fail: a bad `max_bytes`; no valid channel. Warn: an entry that is not a name (by position); each part that cannot be read; the audit log in `logs.channels` (see below). |

Doctor reads the config only for the store lines: it never calls the cache. A `database` store with no `cache`
table is not seen, and every tool call is then denied with `rate_limit_unavailable`.

**The audit-log warning.** When `logs.channels` (or one of its stacks) holds the package's audit channel, an agent
with `logs_search` reads every developer's tool calls and their params. Remove it, unless every key with that Gate
may read the audit.

The `Logs` check covers both logs tools; its texts name `logs_search`.

## Boot rules

Boot validation reads config only, on every boot while `RUNTIME_MCP_ENABLED` is true (under PHP-FPM, on every web
request). In a strict environment a failed rule turns the endpoint off and logs one `critical` line; in a relaxed one
it throws. See [Environments](environments.md#a-bad-config). `doctor` shows each rule by its id:

| Rule | Fails when |
|---|---|
| `api_keys.present` | `auth.driver` is `api_key` and `RUNTIME_MCP_API_KEYS` is empty. A warning instead when `RUNTIME_MCP_STDIO_PRINCIPAL` is a valid name: the HTTP endpoint stays off, and the STDIO server runs. |
| `api_keys.format` | a key entry is not `name:<64 hex>` |
| `auth.driver` | `auth.driver` is not `api_key` or `sanctum` |
| `auth.sanctum.installed` | `auth.driver` is `sanctum` and `laravel/sanctum` is not installed |
| `database.connection` | the database, models or queue plugin is on (the queue plugin when the failed jobs are in a table), and `RUNTIME_MCP_DB_CONNECTION` is unset or names the default connection. An error in a strict environment, a warning in a relaxed one. |
| `plugins.installed` | an enabled plugin's package is not installed |
| `environment.name` | `APP_ENV` is empty or only spaces |
| `tools.class` | `runtime-mcp.tools` is not a list of classes that extend `RuntimeTool`, or names a tool of this package |
| `tools.name` | a custom tool's name is not lower snake case of at most 64 characters |
| `tools.unique` | two active tools share a name |
| `tools.reserved` | a tool is named `search_tools` or `execute_tools`, which the catalog reserves |
| `wrapped_tools.entry` | an entry is not an array with exactly `class`, `name`, `tier` and `open_world` |
| `wrapped_tools.class` | the class is not a concrete `laravel/mcp` tool with a `handle()` method, or is a tool of `laravel/mcp` or of this package |
| `wrapped_tools.name` | the name is not lower snake case of at most 64 characters |
| `wrapped_tools.tier` | the tier is not `read` or `read_sensitive` (`write_safe` arrives in v1.13.0) |
| `wrapped_tools.open_world` | `open_world` is not `true` or `false` |
| `wrapped_tools.renders_app` | the tool renders an MCP App (`#[RendersApp]`) |
| `wrapped_tools.description` | a warning: the tool has no `#[Description]`, keeps the `make:mcp-tool` stub's text, or has a blank one. Add a description so the agent knows when to use it. |
| `prompts.class` | `runtime-mcp.prompts` is not a list of classes that extend `RuntimePrompt` |
| `prompts.name` | a prompt's name is not lower snake case of at most 64 characters |
| `prompts.unique` | two prompts share a name |
| `prompts.tools` | a warning: a prompt needs a tool that is not registered, or names no tool, so it never shows |

The `tools.*` and `prompts.*` rules build each class at boot, so a constructor, `description()` or `schema()` that
throws turns the endpoint off instead of failing every request. A class that PHP cannot load at all (a missing
abstract method, a signature that does not match) is a fatal error that no rule can catch: see
[Custom tools](custom-tools.md#what-runs-at-every-boot).

After a config change, rebuild the route cache (`php artisan route:cache`): a route cached while the config failed is
missing, and a route cached before still answers 404 while the config fails.
