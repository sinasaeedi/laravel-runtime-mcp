# Config

Every key of `config/runtime-mcp.php`, with its default and what it does. `php artisan runtime-mcp:install` publishes
the file; it is never overwritten. Settings that differ per server come from each server's `.env`.

A bad value of a security setting never opens anything: it turns the endpoint off (a boot rule), gives a safe
default, or refuses the tool calls it affects. `php artisan runtime-mcp:doctor` names each one.

**Names are public API.** From v1.0.0 a renamed or removed config key, tool name, prompt name or ability is a major
version.

## The endpoint

| Key | Default | What it does |
|---|---|---|
| `enabled` | `env('RUNTIME_MCP_ENABLED', false)` | Turns the endpoint (and the STDIO server) on. Only `true` turns it on; any other value, `1` included, keeps it off. |
| `path` | `'/mcp'` | The route of the HTTP endpoint. A value that is not a non-empty string registers no route. |
| `middleware` | `[]` | Extra route middleware, for example an IP allow-list or a VPN-only check. A list of class names or aliases; any other value registers no route. See [Host and Origin](host-and-origin.md#your-own-network-rules-middleware). |
| `allowed_hosts` | `null` | The hosts that may reach the route. `null` is the host of `APP_URL`. See [Host and Origin](host-and-origin.md#allowed_hosts). |
| `allowed_origins` | `[]` | A request with an `Origin` header must match one of these. See [Host and Origin](host-and-origin.md#allowed_origins). |

## `auth`

| Key | Default | What it does |
|---|---|---|
| `auth.driver` | `'api_key'` | `api_key` or `sanctum`. Any other value turns the endpoint off. See [Auth and Gates](auth-and-gates.md). |
| `auth.api_keys` | `env('RUNTIME_MCP_API_KEYS')` | The `api_key` driver's keys: `name:sha256hex` pairs, separated by commas. Never put a key in the committed config file. |
| `auth.link_users` | `[]` | The `api_key` driver only: key name => user email. A linked key acts as that `User` for Gates and Policies. |
| `auth.stdio_principal` | `env('RUNTIME_MCP_STDIO_PRINCIPAL')` | The principal name of the STDIO server. Unset, the STDIO server does not start. |

## `environments`

| Key | Default | What it does |
|---|---|---|
| `environments.relaxed` | `['local', 'testing']` | The relaxed environments. Every other environment is strict. See [Environments](environments.md). |

## Limits

| Key | Default | What it does |
|---|---|---|
| `rate_limits.per_principal` | `'120,1'` | Calls per minute for one key: `'attempts,minutes'`. See [Limits](limits.md). |
| `rate_limits.per_tool` | `['db_query' => '60,1']` | Calls per minute for one tool and one key, by tool name. A tool not listed has no limit of its own. |
| `output.max_bytes` | `100_000` | The cap on one copy of the envelope JSON, at least 1,000. A bad value gives 100,000. See [Limits](limits.md#the-output-cap). |

## The database

| Key | Default | What it does |
|---|---|---|
| `read_only_transactions.connections` | `null` | The connections, besides the default one, on which every read tool opens a read-only transaction. `null` is the default connection only. List every other connection your app code (or your own tool) can write through. A bad entry makes every tool call fail. See [Custom tools](custom-tools.md#what-the-read-only-transaction-blocks). |
| `database.connection` | `env('RUNTIME_MCP_DB_CONNECTION')` | The read-only connection: a connection of `config/database.php` whose user can only `SELECT`. Unset, or the default connection, turns the endpoint off in a strict environment while the database, models or queue plugin is on. See [The read-only role](read-only-role.md). |
| `database.statement_timeout_ms` | `5000` | The statement timeout of every package query, 1 to 2147483647. A bad value gives 5000, never 0. |
| `database.max_rows` | `500` | The most rows `db_query` returns, limited inside the database. A bad value gives 500. |
| `database.denied_tables` | `['password_reset_tokens', 'personal_access_tokens', 'sessions', 'oauth_access_tokens', 'jobs', 'job_batches', 'cache', 'cache_locks']` | Tables that get no grant at all. `install` prints the grants from this list, and `doctor` checks them. With a table prefix, list the names without it. |
| `database.masked_columns` | `['password', 'remember_token', '*token*', '*secret*', '*api_key*']` | Column patterns that get no grant, so the database hides them in every SQL form. `*` is the only wildcard; the match is case-insensitive and whole: `password` matches `PASSWORD`, not `password_changed_at`. Add any PII the agent must not see. |

Both lists must be lists of names. Anything else makes `install` print an error and no SQL, makes `doctor` fail, and
a bad `denied_tables` makes every tool that filters tables (`db_schema`, `model_show`, the failed-job tools) answer
`unavailable`: never a list without the filter.

## `models`

| Key | Default | What it does |
|---|---|---|
| `models` | `[]` | The models `model_show` may show: alias => `['class' => …, 'relations' => [...], 'appends' => [...]]`. See [Tools](tools.md#model_show). |

## `queue.names`

| Key | Default | What it does |
|---|---|---|
| `queue.names` | `null` | The queues `queue_overview` watches. |

Three shapes:

```php
'queue' => [
    'names' => null,                                // the default queue of the default connection only
    // 'names' => ['default', 'emails'],            // queues on the default connection
    // 'names' => ['redis' => ['default', 'emails'], 'database' => ['reports']], // connection => queues
],
```

`null` watches only the **default** connection and its default queue, because a stock `config/queue.php` lists
connections that the app does not use. Name each other connection in the map. An empty list or another value is
reported as `unavailable`, and `doctor` warns.

## `logs`

| Key | Default | What it does |
|---|---|---|
| `logs.channels` | `['stack']` | The log channels `logs_search` and `logs_recent_errors` may read: channel names from `config/logging.php`. The first is the default. See [Logs](logs.md). |
| `logs.max_bytes` | `200_000` | The read budget of one call, in bytes, at least 10,000. A bad value gives 200,000. |

## `redaction`

| Key | Default | What it does |
|---|---|---|
| `redaction.extra_patterns` | `[]` | Your own secret patterns, added to the built-in ones: a regex string, or `['pattern' => …, 'type' => …]`. A bad entry makes every tool call fail until it is fixed. See [Redaction](redaction.md#your-own-patterns-redactionextra_patterns). |

## `audit`

| Key | Default | What it does |
|---|---|---|
| `audit.channel` | `'runtime-mcp'` | The log channel of the audit. The package registers it as a daily JSON channel if your app has none. See [Audit](audit.md). |
| `audit.days` | `90` | The retention of the package's audit channel, in days. Params can hold PII. |

## `plugins`

| Key | Default | What it does |
|---|---|---|
| `plugins.core` | `true` | `app_info` and the `health_check` prompt |
| `plugins.models` | `true` | `model_show` and the `explain_record` prompt |
| `plugins.database` | `true` | `db_schema`, `db_query` |
| `plugins.queue` | `true` | `queue_overview`, the three failed-job tools and the `investigate_failed_jobs` prompt |
| `plugins.logs` | `true` | `logs_search`, `logs_recent_errors` and the `triage_recent_errors` prompt |

A plugin is on only when its value is `true` (or, for a base plugin, when you leave its key out). A key that this
version does not know does nothing; `doctor` warns. See [Plugins](plugins.md).

## Your own tools and prompts

| Key | Default | What it does |
|---|---|---|
| `tools` | `[]` | Your own tools: a list of class names, each extending `RuntimeTool`. A tool of this package is turned on in `plugins`, never listed here (`tools.class`); a name may not clash with an active built-in tool (`tools.unique`); each needs a Gate `runtime-mcp.<name>`. See [Custom tools](custom-tools.md). |
| `wrapped_tools` | `[]` | Official `laravel/mcp` tools that run behind the pipeline: entries with `class`, `name`, `tier` and `open_world`. See [Wrapped tools](wrapped-tools.md). |
| `prompts` | `[]` | Your own prompts: a list of class names, each extending `RuntimePrompt`. See [Prompts](prompts.md). |

## `catalog`

| Key | Default | What it does |
|---|---|---|
| `catalog.enabled` | `false` | `true` puts every tool behind `search_tools` and `execute_tools`. Only the bool `true` turns it on. See [Catalog](catalog.md). |

## Keys from other config files

The package reads, and never changes: `app.url` (the default allowed host), `app.name`, `database.default` and
`database.connections`, `queue.default`, `queue.connections` and `queue.failed`, `logging.channels`, `cache.limiter`,
`cache.default` and `cache.stores` (the rate limiter), `auth.defaults.guard` and its provider, `sanctum.expiration`,
and `mcp.tool_search.*` (the catalog cap).
