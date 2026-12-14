# Changelog

All notable changes to `sinasaeedi/laravel-runtime-mcp` are listed here, newest first. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses
[Semantic Versioning](https://semver.org/spec/v2.0.0.html). Before `1.0.0`, beta releases (`1.0.0-beta.1`,
`1.0.0-beta.2`, …) collect feedback, and a name can still change. From `1.0.0`, the public API below is stable: a change
to it needs a new major version.

## [Unreleased]

## [1.0.0-beta.1] - 2026-12-14

The first beta release: a safe, read-only MCP server for a running Laravel app. The server enforces the limits, not
the agent.

### Added

- **Security layers.** A read-only database connection with column grants (`masked_columns`, `denied_tables`); agent
  SQL as one prepared statement in a read-only transaction, with a statement timeout, a row limit inside the database
  and a session reset after each call; a read-only transaction around app code on the default connection and on each
  connection in `read_only_transactions.connections`; default-deny Gates, checked again on every call; rate limits per
  key and per tool; redaction of known secret formats with typed markers; an output size cap; an audit entry and an
  event for every call, denied and failed ones too, and for every rejected request; Host and Origin checks; boot
  validation that turns the endpoint off on a bad security setting.
- **Many environments.** One endpoint per server; the server name, the instructions, every result and every audit
  entry name the environment; every environment outside `environments.relaxed` gets the strict rules.
- **Auth.** API keys in each server's `.env`, as hashes, and Sanctum tokens with the exact `runtime-mcp` ability. A
  `*` token and a browser session cookie never work.
- **Tools.** `app_info`, `model_show`, `db_schema`, `db_query`, `queue_overview`, `queue_failed_jobs_list`,
  `queue_failed_jobs_summary`, `queue_failed_job_show`, `logs_search` and `logs_recent_errors`. Every result uses one
  envelope, declared as the tool's `outputSchema`, and says why a result is empty or partial. The two log tools report
  their progress.
- **Prompts.** Four investigation playbooks: `health_check`, `explain_record`, `investigate_failed_jobs` and
  `triage_recent_errors`. A prompt shows only when the Gates allow every tool it needs.
- **Your own tools.** `tools` for tools that extend `RuntimeTool`, `wrapped_tools` for official `laravel/mcp` tools
  behind the same pipeline, `prompts` for your own playbooks, an optional tool catalog (`catalog.enabled`), and a test
  kit for your tools.
- **Commands.** `runtime-mcp:install`, `runtime-mcp:key`, `runtime-mcp:token`, `runtime-mcp:doctor` and
  `runtime-mcp:make-tool`.
- **Docs.** The README, [the docs](docs/README.md), [the threat model](docs/threat-model.md),
  [the security test inventory](tests/Security/README.md) and [the security policy](SECURITY.md).

### Supported

<!-- requirements:start -->
- PHP 8.2, 8.3, 8.4 and 8.5 (Laravel 13 needs PHP 8.3 or later)
- Laravel 12 (from 12.77.0) and 13 (from 13.46.0)
- PostgreSQL 17, MySQL 8.4, MariaDB 10.11 and 11.4
<!-- requirements:end -->

### Public API

From `1.0.0`, a change to any of these needs a new major version:

- **Config keys:** every key of `config/runtime-mcp.php`, as [the config page](docs/config.md) lists them, under the
  top-level keys `enabled`, `path`, `middleware`, `allowed_hosts`, `allowed_origins`, `auth`, `environments`,
  `rate_limits`, `output`, `read_only_transactions`, `database`, `models`, `queue`, `logs`, `redaction`, `audit`,
  `plugins`, `tools`, `wrapped_tools`, `prompts` and `catalog`.
- **Tool names and abilities:** `app_info` (`runtime-mcp.app_info`), `model_show` (`runtime-mcp.model_show`),
  `db_schema` (`runtime-mcp.db_schema`), `db_query` (`runtime-mcp.db_query`), `queue_overview`
  (`runtime-mcp.queue_overview`), `queue_failed_jobs_list` (`runtime-mcp.queue_failed_jobs_list`),
  `queue_failed_jobs_summary` (`runtime-mcp.queue_failed_jobs_summary`), `queue_failed_job_show`
  (`runtime-mcp.queue_failed_job_show`), `logs_search` (`runtime-mcp.logs_search`) and `logs_recent_errors`
  (`runtime-mcp.logs_recent_errors`).
- **Prompt names** (Claude Code builds slash commands from them): `health_check`, `explain_record`,
  `investigate_failed_jobs` and `triage_recent_errors`.
- **The result envelope and its `outputSchema`:** the fields `environment`, `status`, `note`, `truncated` and `data`;
  the status values `ok`, `empty`, `partial` and `unavailable`; the tiers `read` and `read_sensitive`.
- **The plugin keys** of `plugins` (`core`, `models`, `database`, `queue`, `logs`) and the boot rule ids that
  `runtime-mcp:doctor` prints ([the doctor page](docs/doctor.md)).
- **The PHP classes your code uses:** `SinaSaeedi\RuntimeMcp\Tools\Contracts\RuntimeTool`,
  `SinaSaeedi\RuntimeMcp\Tools\Tier`, `SinaSaeedi\RuntimeMcp\Tools\ToolInput`, `SinaSaeedi\RuntimeMcp\Tools\ToolResult`,
  `SinaSaeedi\RuntimeMcp\Prompts\Contracts\RuntimePrompt`, `SinaSaeedi\RuntimeMcp\Principal`, the events
  `SinaSaeedi\RuntimeMcp\Audit\Events\ToolCalled`, `SinaSaeedi\RuntimeMcp\Audit\Events\ToolDenied`,
  `SinaSaeedi\RuntimeMcp\Audit\Events\ToolFailed`, `SinaSaeedi\RuntimeMcp\Audit\Events\AuthFailed` and
  `SinaSaeedi\RuntimeMcp\Audit\Events\BootValidationFailed`, and the test kit
  `SinaSaeedi\RuntimeMcp\Testing\RuntimeMcp`.
- **The command names** above.

[Unreleased]: https://github.com/sinasaeedi/laravel-runtime-mcp/compare/v1.0.0-beta.1...HEAD
[1.0.0-beta.1]: https://github.com/sinasaeedi/laravel-runtime-mcp/releases/tag/v1.0.0-beta.1
