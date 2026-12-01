# Plugins

Each integration is a plugin that the operator turns on. v1.0.0 ships five base plugins, all on by default; later
releases add plugins for other packages (Horizon, Pulse, Filament and more), each off by default.

## How a plugin works

- **On or off** in `runtime-mcp.plugins`:

  ```php
  'plugins' => [
      'core' => true,
      'models' => true,
      'database' => true,
      'queue' => true,
      'logs' => false, // turns off logs_search, logs_recent_errors and the triage_recent_errors prompt
  ],
  ```

  A plugin is on only when its value is `true` (or, for a base plugin, when you leave its key out). A key that this
  version does not know does nothing; `doctor` warns about it.
- **Its package.** A plugin for a package works only when that package is installed (checked with Composer's installed
  versions). Enabling a plugin whose package is missing turns the endpoint off in a strict environment (the boot rule
  `plugins.installed`), and `doctor` reports it. The base plugins need no package.
- **Its tools and prompts** register only while it is on. A plugin that is off takes its prompts away.
- **The read-only connection.** A plugin that reads the database uses the read-only connection for every read of its
  own, and boot validation then needs `database.connection`.
- **Its own checks.** A plugin can add boot rules and `doctor` checks; they run only while it is on.
- **Gates.** Turning a plugin on exposes nothing by itself: each tool still needs its Gate.
- `install` detects installed packages and suggests which plugins to enable. In v1.0.0 it says "No optional plugin in
  this version matches your installed packages."

`app_info` lists the active plugins with their descriptions.

## `core`

"Facts about the running app: versions, drivers and flags." No package. Tool: [`app_info`](tools.md#app_info).
Prompt: [`health_check`](prompts.md#health_check) (it also needs `queue_overview`, so it shows only while the `queue`
plugin is on too).

## `models`

"One record of an allow-listed Eloquent model, with only the columns the agent may see." No package. Needs the
read-only connection. Tool: [`model_show`](tools.md#model_show). Prompt: [`explain_record`](prompts.md#explain_record).
`doctor` adds the **Models** check (each entry of `runtime-mcp.models` and its relations).

## `database`

"The database schema and read-only SQL on the read-only connection." No package. Needs the read-only connection. Tools:
[`db_schema`](tools.md#db_schema), [`db_query`](tools.md#db_query).

## `queue`

"Queue sizes and failed jobs." No package. Tools: [`queue_overview`](tools.md#queue_overview),
[`queue_failed_jobs_list`](tools.md#queue_failed_jobs_list),
[`queue_failed_jobs_summary`](tools.md#queue_failed_jobs_summary),
[`queue_failed_job_show`](tools.md#queue_failed_job_show). Prompt:
[`investigate_failed_jobs`](prompts.md#investigate_failed_jobs). It needs the read-only connection while the failed
jobs are stored in a table. `doctor` adds the **Queues** and **Failed jobs** checks.

## `logs`

"Search the log files and group recent errors." No package. Tools: [`logs_search`](tools.md#logs_search),
[`logs_recent_errors`](tools.md#logs_recent_errors). Prompt: [`triage_recent_errors`](prompts.md#triage_recent_errors).
It reads files, not the database. `doctor` adds the **Logs** check. See [Logs](logs.md) for the supported setups.

## Your own tools

A team's own tools are not plugins: list them in `runtime-mcp.tools` (see [Custom tools](custom-tools.md)), or wrap an
official `laravel/mcp` tool in `runtime-mcp.wrapped_tools` (see [Wrapped tools](wrapped-tools.md)).
