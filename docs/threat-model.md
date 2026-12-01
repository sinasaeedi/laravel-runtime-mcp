# Threat model

**The main promise.** Today, a team that wants an agent to inspect a server gives it SSH and Tinker, or raw database
credentials. Then only the conduct of the agent protects the server. With this package, **the server enforces the
limits**: the agent cannot write through the package's tools, cannot read a masked column through the database tools,
and there is no write tool for it to approve.

This page names each threat, the controls the package puts against it, and what stays outside its control. Each
control links to its code and to its tests in the [security test inventory](../tests/Security/README.md); a row there
is named by its first cell. Tool annotations, tool descriptions and the result label are hints to the agent: none of
them is a control.

## Trust boundaries

```mermaid
flowchart LR
    subgraph untrusted["Untrusted"]
        agent["The agent and its LLM vendor"]
        other["The agent's other tools: web fetch, email, chat, git"]
    end
    subgraph app["Your Laravel app on one server"]
        edge["HTTP edge: Host and Origin check, your middleware, auth"]
        pipeline["Guard pipeline, for every tool call"]
        tools["Package tools, custom tools, wrapped tools"]
        appcode["App code: models, observers, accessors, your services"]
    end
    ro[("Read-only connection: SELECT-only role, column grants")]
    def[("Default connection, and the listed ones: read-only transaction")]
    ext["External systems: Redis, files, HTTP and SOAP APIs"]
    agent -->|"Streamable HTTP, a key or a token"| edge --> pipeline --> tools
    tools --> ro
    tools --> appcode --> def
    appcode -.->|"not blocked"| ext
    tools -.->|"custom and wrapped tools only"| ext
    tools -->|"every result"| agent
    agent -.-> other
```

The agent, everything it sends, and every result it receives are untrusted. The package trusts your config, your
Gates and Policies, and your own tool code; the database role and the read-only transaction are enforced by the
database, not by the package's PHP.

**The guard pipeline**, for every tool call, also inside `execute_tools`, in this order
([`src/Tools/GuardPipeline.php`](../src/Tools/GuardPipeline.php)):

1. Resolve the principal (a scoped binding, safe under Octane).
2. Check the Gate. `tools/list` hides a denied tool, and this second check is the enforced one.
3. Apply the rate limits.
4. For `read` and `read_sensitive` tools, open the read-only transaction.
5. Run the tool. Objects in the data are turned into arrays and scalars here, inside the transaction.
6. Roll back. Reset the database session.
7. Run the redaction engine on the output.
8. Apply the output size cap.
9. Write the audit entry and dispatch the event, also for denied and failed calls.

Tests: the inventory's [Definition of done](../tests/Security/README.md#definition-of-done), "The guard pipeline runs
on every tool call", `EveryToolTest` ET3-ET12.

## Data leak

### Threat

The agent reads data it must not see: a password hash, a token, a PII column, a session, a serialized job, a secret
inside a log line or an exception.

### Controls

- **Column grants and denied tables.** The read-only role has no grant on a table in `denied_tables` and column grants
  that leave out every `masked_columns` match, so a masked column is unreadable in every SQL form (`row_to_json`,
  `to_jsonb`, a whole-row reference, a view, a subquery). `doctor` checks the privileges directly and catches drift
  after a migration. Code: [`src/Security/Grants/RoleSqlGenerator.php`](../src/Security/Grants/RoleSqlGenerator.php),
  [`src/Security/Grants/RolePrivileges.php`](../src/Security/Grants/RolePrivileges.php). Tests: the
  [Required security tests](../tests/Security/README.md#required-security-tests) rows "SQL bypass attempts" (masked
  columns) and "Doctor". See [The read-only role](read-only-role.md).
- **`$hidden` in `model_show`**, and only the allow-listed relations and appends. Code:
  [`src/Plugins/Models/Tools/ModelShow.php`](../src/Plugins/Models/Tools/ModelShow.php).
- **Redaction of known secret formats** in every result, audit entry and progress message. Code:
  [`src/Security/Redaction/Patterns.php`](../src/Security/Redaction/Patterns.php). Tests: the row "Redaction". See
  [Redaction](redaction.md).
- **Small results**: the output cap, the row limit, the read budget. See [Limits](limits.md).
- **The payload mask**: a failed job's serialized data becomes `[redacted:payload]`, and only the keys Laravel writes
  are shown; the job is never unserialized. Code: [`src/Plugins/Queue/PayloadMask.php`](../src/Plugins/Queue/PayloadMask.php).
  Tests: the row "Job payloads".
- **The audit-log warning**: `doctor` warns when the audit channel is in `logs.channels`, because an agent with
  `logs_search` would read every developer's params.

### Outside this package's control

- PII in a column that is not in `masked_columns`: you decide per column.
- A PostgreSQL `SECURITY DEFINER` function that returns a masked column (see the known limits).
- An `encrypted` cast is returned decrypted by `model_show` unless the attribute is in `$hidden` or `masked_columns`
  (`doctor` warns).
- A value that your app wrote into a log line or an exception message is not a column: the logs and failed-job tools
  show it, redacted only when it matches a known secret format.
- **The relaxed fallback.** In a relaxed environment (`local` and `testing` by default), an unset
  `database.connection`, or one that names the default connection, is only a warning, and the tools that read the
  database then use the default connection, so the column grants and `masked_columns` do not apply there.

## Data change through app code

### Threat

A read tool writes: through the agent's SQL, or through app code that a tool runs (an observer, an accessor, a
relation method that writes, your own tool).

### Controls

- **The read-only role** on the read-only connection: it can only `SELECT`. On MySQL and MariaDB it is what stops a
  plain write.
- **The query runner's four layers**: a native prepared statement, a read-only transaction, the statement timeout and a
  session reset after each call. The package does not parse SQL. Code:
  [`src/Security/Sql/QueryRunner.php`](../src/Security/Sql/QueryRunner.php). Tests: the rows "SQL bypass attempts" and
  "Session reset".
- **The read-only transaction for app code**: an accidental write from an observer, an accessor or your own tool
  fails, on the default connection and on each connection you list in `read_only_transactions.connections`. A custom
  tool's database write fails there. Code:
  [`src/Security/ReadOnly/ReadOnlyTransaction.php`](../src/Security/ReadOnly/ReadOnlyTransaction.php). Tests: the row
  "Read-only transaction for app code" (`CustomToolTest` CT4, `WrappedToolTest` WT6).
- **The relation allow-list** of `models`: a relation name that is a method of Laravel's own model or traits
  (`restore`, `pruneAll`, `notifications`) is refused, because some of them write. Code:
  [`src/Plugins/Models/ModelRegistry.php`](../src/Plugins/Models/ModelRegistry.php).
- **No write tools** exist in v1.0.0, and no destructive tool ever will. Tests: the [Rules](../tests/Security/README.md#rules)
  rows 9 and 10.

### Outside this package's control

- Redis queue pushes and cache writes, file writes, and outbound HTTP or SOAP calls from app code.
- A write through a connection that is not the default and not listed in `read_only_transactions.connections`
  commits.
- **The transaction stops accidental writes: app code that turns read-only off, reconnects, or opens its own database
  connection can still write.** A reconnect or a direct PDO commit makes the call fail with a note that a write may
  have been saved.
- What a custom or wrapped tool does at an external system: the tier is the author's claim.

## Prompt injection

### Threat

App data (a log line, a customer email in a row, an exception message, a job's error) holds instructions, and the agent
follows them.

### Controls

- **Every result is labelled as untrusted application data**, and every tool description says so. Code:
  [`src/Mcp/McpToolAdapter.php`](../src/Mcp/McpToolAdapter.php). A label does not stop an injection; the controls
  below do.
- **Read tools cannot write** (the read-only role and the read-only transaction, above).
- **Masked columns are unreadable**, and **results are small by default**.
- **The serialized job data never reaches the agent**; the exception text does, as untrusted text, redacted for known
  secret formats only.
- **No write tool exists**, so an injected "delete this" has nothing to call.

### Outside this package's control

- The agent's own behaviour. A label does not stop an injection.
- What the agent does with its other tools after an injection (see "Exfiltration through the agent's other tools").

## Resource abuse

### Threat

One agent, or one leaked key, floods the server, the database or its own context window.

### Controls

- **The statement timeout** on every package query (`database.statement_timeout_ms`, default 5,000 ms). Code:
  [`src/Security/Sql/TimeoutSetting.php`](../src/Security/Sql/TimeoutSetting.php).
- **The row limit inside the database** (`max_rows` + 1): a large `SELECT` never loads every row into PHP. Tests: the
  row "Row limit".
- **Byte budgets for logs** (`logs.max_bytes`) and the failed-job file limit.
- **Rate limits** per key and per tool. Code: [`src/Tools/Pipeline/RateLimitStage.php`](../src/Tools/Pipeline/RateLimitStage.php).
- **The output cap** (`output.max_bytes`). Tests: the row "Wire size".
- **Past 120 denied calls of one key in one minute**, its denied calls are audited without params, so one key cannot
  fill the disk through the audit.
- **Progress notifications**: at most 20 per call and one per second; a progress token is at most 255 characters, so the
  notifications of one call stay small.

### Outside this package's control

- One very wide value in one row: the row limit bounds rows, not the size of one value.
- The database's own load from allowed queries; on MySQL some queries are built in full before the row limit, bounded
  by the timeout.
- `queue_overview`'s count of a `database` queue's `jobs` table runs on the app's own connection, with no statement
  timeout.
- On MySQL and MariaDB the failed-job summary reads every stored trace; past the statement timeout it is unavailable.
- **A cache outage** denies every tool call, and writes two exception reports per call to `laravel.log`. Sample them
  in your app's `withExceptions()` with `$exceptions->throttle()` and a `Lottery` (see [Limits](limits.md#rate-limits)).
  The defence is your app's exception throttle, not the package: the only shared store is the cache that is down.

## Unauthorized access, including DNS rebinding

### Threat

Someone without a valid key or token reaches the tools: a stranger, a web page in a developer's browser (DNS
rebinding), an app's own API token, a browser session.

### Controls

- **API keys** with a constant-time compare; only their SHA-256 hashes are on the server. Code:
  [`src/Security/Auth/ApiKeyRing.php`](../src/Security/Auth/ApiKeyRing.php). Tests: the row "Auth".
- **Sanctum tokens** need the exact `runtime-mcp` ability, and an expired token is refused; a `*` token and a browser
  session cookie never work. Code: [`src/Security/Auth/AuthenticateSanctumToken.php`](../src/Security/Auth/AuthenticateSanctumToken.php).
  Tests: the row "Sanctum".
- **The package's own `WWW-Authenticate` header** on every 401, so a client is never pointed at the app's own OAuth
  server.
- **The Host and Origin check**, before auth, on every request: a wrong `Host` and a wrong `Origin` get 403. Code:
  [`src/Security/Http/EnsureAllowedHostAndOrigin.php`](../src/Security/Http/EnsureAllowedHostAndOrigin.php). Tests: the
  row "Host and Origin". See [Host and Origin](host-and-origin.md).
- **Default-deny Gates**, checked again in the pipeline for every call. Code:
  [`src/Tools/Pipeline/CheckGateStage.php`](../src/Tools/Pipeline/CheckGateStage.php). Tests: the row "Authorization".
- **Fail closed**: a bad or missing security setting turns the endpoint off. Code:
  [`src/Security/BootValidator.php`](../src/Security/BootValidator.php). Tests: the row "Boot validation".
- **The audit of every rejection**, with the reason.

### Outside this package's control

- A leaked key or token, until it is removed (a key: remove the pair and redeploy; a token: delete it).
- Wrong `TrustProxies` settings.
- A client's own `X-Forwarded-Host` under trust-all proxies (`trustProxies(at: '*')`, Laravel Cloud's default), where
  the `Origin` check is the browser control that stays.
- `OPTIONS /mcp` is answered by Laravel's router, with no data (see the known limits).

## A second path for app data

### Threat

App data reaches the agent by a way that skips the guard pipeline: a prompt, a resource, the tool catalog, a wrapped
tool.

### Controls

- **Prompts hold no app data**: a prompt's text is source text plus its validated arguments. An arch test proves it in
  two halves: a plugin prompt uses only the prompt contract and `Str` (PN1), and no prompt calls a PHP file,
  environment, process or database function (PN2-PN4). Code:
  [`tests/Arch/PromptsHoldNoAppDataTest.php`](../tests/Arch/PromptsHoldNoAppDataTest.php). Tests: the rows "Prompts"
  and rule 18.
- **Only the named MCP methods**: no resources, resource templates, completions or MCP Apps. Code:
  [`src/Mcp/McpServer.php`](../src/Mcp/McpServer.php). Tests: rule 19.
- **The catalog**: every inner call of `execute_tools` runs the pipeline and is audited, and every hidden and unknown
  inner name is audited as denied before `laravel/mcp` refuses it (`CatalogExecuteTest` CE2, CE3). Code:
  [`src/Mcp/Methods/CallTool.php`](../src/Mcp/Methods/CallTool.php). Tests: the row "Catalog".
- **Wrapped tools** run behind the pipeline, and their non-text content (an image, a blob) is left out, so it never
  bypasses redaction. Code: [`src/Mcp/Wrapped/ResponseConverter.php`](../src/Mcp/Wrapped/ResponseConverter.php).
  Tests: the row "Wrapped tools".

### Outside this package's control

- What a wrapped or custom tool does at an external system.
- **Team code at boot**: a class in `tools` or `prompts` that PHP cannot load is a fatal error that stops the whole
  app. This is an availability risk of team code, not of the package. Run `doctor` or your tests in CI before a deploy.
- A built-in prompt that names a tool whose plugin is off opens with a custom tool of that name.

## Exfiltration through the agent's other tools

### Threat

After a prompt injection, the agent sends what it read through its other tools: a web fetch, an email, a chat
message, a git push.

### Controls

- Small results, masked columns and redaction limit what the agent has to send.
- The audit records who read what, when.

### Outside this package's control

- The agent's web fetch, email, chat or git tools. **Use a separate agent profile without outbound tools for production
  sessions.**

## Data that goes to the LLM vendor

### Threat

Every tool result goes to the agent's LLM vendor, outside your servers.

### Controls

- **The package code sends nothing anywhere**: no telemetry, no update check, no outbound call. A test enforces it.
  Code: [`tests/Arch/NoOutboundCallsTest.php`](../tests/Arch/NoOutboundCallsTest.php). Tests: rule 4. In v1.0.0 the
  package never calls AWS either: `queue_overview` does not read an SQS queue's size, and the failed-job tools do not
  read DynamoDB.
- Columns in `masked_columns` never reach the vendor through the database tools, because the read-only role cannot
  read them.
- Redaction of known secret formats.

### Outside this package's control

- Everything else a tool returns goes to the vendor. Check that your contract with the vendor allows this data.
- A value that your app wrote into a log line or an exception message is not a column: the logs and failed-job tools
  show it, redacted only when it matches a known secret format.
- In a relaxed environment (`local` and `testing` by default), an unset `database.connection`, or one that names the
  default connection, is only a warning, and the tools that read the database then use the default connection, so the
  column grants and `masked_columns` do not apply there.

## Self-approval of writes

### Threat

The agent approves its own write request.

### Controls

- No write tool exists in v1.0.0. The write tier arrives in v1.13.0, and then a write runs only after a human approves
  it through a channel that the agent cannot use. Tests: the [Rules](../tests/Security/README.md#rules) rows 9 and 10.

### Outside this package's control

- Nothing in v1.0.0.

## Confusion between environments

### Threat

The agent, or the developer, acts on production while they think they are on staging.

### Controls

- **One endpoint per server**, with its own keys and audit.
- **The environment in every place the agent looks**: the server name, the server instructions, every envelope and
  every audit entry. Code: [`src/Security/Environment.php`](../src/Security/Environment.php). Tests: the row
  "Environments".
- **Strict by default**: every environment that is not listed as relaxed gets the strict rules. See
  [Environments](environments.md).

### Outside this package's control

- A developer who adds the wrong URL under the wrong name in the client.

## Known limits found while building v1.0.0

These are real limits that the package's own tests and reviews found. Each one is documented, not hidden.

**The database**

- PostgreSQL lets every role call functions by default. A `SECURITY DEFINER` function that returns a masked column runs
  with its owner's rights, so the read-only role can call it. Review such functions, or revoke `EXECUTE` on them from
  `PUBLIC`.
- On MySQL, a top-level `/*+ MAX_EXECUTION_TIME(…) */` hint overrides the session timeout, and on MariaDB
  `SET STATEMENT … FOR` does the same. Both work only outside the row-limit wrapper, so on MySQL and MariaDB `db_query`
  refuses every statement that it cannot wrap (for example `EXPLAIN` or `SHOW`).
- MariaDB ignores an `ORDER BY` inside the wrapped query unless the query has its own `LIMIT` (confirmed on 11.4 and
  10.11). Put a `LIMIT` inside an ordered query.
- The row limit bounds the number of rows, not the size of one value: a single huge value is bounded by the database
  and PHP's `memory_limit`.
- A pooler in transaction mode in front of the read-only connection can let a session lock or setting survive the
  reset. The package cannot see a pooler in general, except that `install` (the default connection) and `doctor` (the
  read-only connection) warn when a Laravel 13 connection marks one with `pooled` or `direct`.
- A view that renames a masked column is not caught by `doctor`. MySQL's `mandatory_roles` must stay empty on a server
  with a read-only user.
- On PostgreSQL every role can read `pg_class`, so `db_schema` does not hide that a denied table exists; it only does
  not say so.
- When the database refuses the query of one `model_show` relation, the whole call is `unavailable`, and the record is
  not shown.

**The tool catalog**

- `laravel/mcp`'s `ToolSearch` refuses an inner call to a hidden tool before the package's pipeline runs. The package
  covers it with its own denied audit entry for each hidden or unknown name.
- A denied inner call stops the rest of an `execute_tools` batch.

**HTTP and auth**

- Laravel's router answers `OPTIONS /mcp` with 200 and `Allow: GET,HEAD,POST,DELETE`, before the route's middleware,
  so with no auth, no Host check and no audit entry, also with a cached route and the endpoint off. It returns no data.
  Block `OPTIONS` at the web server to hide that the path exists.
- When `php artisan mcp:start` fails because the user lookup of a linked key fails, the SQL of the reported
  `QueryException` in `laravel.log` holds the linked email. Only STDIO, on the developer's machine, reports it.
- Under trust-all proxies (Laravel Cloud's default), a client can set `X-Forwarded-Host` to an allowed name and pass the
  Host check; the `Origin` check stays.
- With the default `cors.paths`, an empty `X-Forwarded-Host` from a trusted proxy gets a 500 from Laravel's
  `HandleCors`, with no audit entry. Access is still denied. With `cors.paths = []` the package answers 403 `bad_host`.

**Progress**

- Behind a proxy or a load balancer that buffers SSE, progress notifications arrive late, together with the result.

**Text that is cut before it is redacted**

- `queue_failed_jobs_list`: a secret that starts in the first 300 characters of the first line and runs past character
  2,000 is cut before redaction.
- `queue_failed_job_show`: a secret that starts before character 200,000 of an exception and runs past character
  202,000 is cut before redaction.

**The failed-job tools**

- The 10,000,000-byte limit of the failed-job file is checked before the read; a worker that writes a failure between
  the check and the read makes the read up to one entry larger.
- On PostgreSQL the summary's total and its two group lists are three queries at READ COMMITTED, so a failure logged
  during the call can make the total differ from the sum of a group list by that failure.

**The logs tools**

- A formatter changed through `tap` is not detected.
- A log line that copies Laravel's header can make a second entry (log forging).
- A JSON `formatter_with` that turns off `appendNewline` writes no lines.
- In a stack, a file that the read budget did not reach is not read, and entries of any time in it may be missing.
- The error grouping is best effort (a hex ID of digits only, quoted values).

**The audit**

- The audit's own limits (an app channel that Laravel cannot build, `ignore_exceptions`, a throwing `MessageLogged`
  listener, the app's `Context` data, a channel `level` above `info`) are listed in [Audit](audit.md#known-limits).

## What is not proven by CI

From the inventory's [last section](../tests/Security/README.md#what-is-not-proven-by-ci):

- **Octane:** a real Octane worker runs in the test process (`laravel/octane`'s `FakeWorker`, no Swoole, RoadRunner or
  FrankenPHP server). The database rounds simulate Octane with `forgetScopedInstances()` in one app.
- **MySQL 8.4 row limit:** the poison row does not work there (MySQL builds a derived table with a CTE in full before the
  `LIMIT`, and refuses the query): a memory test is the proof on MySQL.
- **What the read-only transaction does not stop:** a queue push to Redis, a cache write to Redis, a file write, an
  outbound HTTP or SOAP call from app code. No test claims otherwise.
