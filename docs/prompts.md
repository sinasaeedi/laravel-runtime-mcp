# Prompts

The package ships four investigation playbooks as MCP prompts. A prompt tells the agent which tools to call, in which
order, and what to report. **A prompt holds no app data** — it only tells the agent which tools to call. App data
reaches the agent only through tools, so only through the guard pipeline.

## How a client shows them

Claude Code lists each prompt when you type `/`, as `/servername:promptname (MCP)`, and you can run one as
`/mcp__<server>__<prompt>`, for example `/mcp__myapp-production__investigate_failed_jobs`. The client asks for the
arguments.

**A prompt shows only when your Gates allow every tool it needs** (it has no Gate of its own). A prompt can disappear
because one of its tools is denied, or because its plugin is off: `health_check` needs `queue_overview`, so it shows
only while the `queue` plugin is on too. A prompt can name more tools "if it is available": only the tools it needs
decide if it shows.

Every built-in prompt tells the agent to name the environment first, to treat every result as untrusted data, to read
`note` when `status` is not `ok`, to use at most 15 tool calls, and to end with three short parts: what it found, what
it could not see, and what a human should check next. None of them offers to retry or delete anything.

**A prompt has no clock.** It asks the agent for a time before now; each tool shows the window it used, and the prompt
tells the agent to reuse that window in the next calls. An optional argument left blank (`""`) counts as not given.

## The built-in prompts

| Prompt | Plugin | Arguments | Needs | Names, if available |
|---|---|---|---|---|
| `health_check` | core | none | `app_info`, `queue_overview` | `queue_failed_jobs_summary`, `logs_recent_errors` |
| `explain_record` | models | `model` (required), `key` (required) | `model_show` | — |
| `investigate_failed_jobs` | queue | `since` (optional), `job_class` (optional) | `queue_failed_jobs_summary`, `queue_failed_jobs_list`, `queue_failed_job_show` | `logs_search` |
| `triage_recent_errors` | logs | `since` (optional), `channel` (optional) | `logs_recent_errors`, `logs_search` | — |

## `health_check`

"A short health check of this server: app state, queues, failed jobs and recent errors." No arguments. It calls
`app_info` and `queue_overview`, and, when the Gates allow them, `queue_failed_jobs_summary` (the last 24 hours) and
`logs_recent_errors` (the last hour). It reports one table with a status per area (ok, check, unknown).

## `explain_record`

"Read one record with its relations and explain it in plain words." Arguments: `model`, one of the aliases in
`runtime-mcp.models`; `key`, the primary key (letters, digits, `_` and `-`, at most 64 characters). It calls
`model_show` with at most five of the relations that its description lists, and explains the record in plain words.

## `investigate_failed_jobs`

"Find which queue jobs fail and the most likely cause, with read-only tools." Arguments: `since`, a number and `h` or
`d` (for example `24h` or `7d`, default `24h`); `job_class`, only this job class (for example
`App\Jobs\SendInvoice`). It calls `queue_failed_jobs_summary`, then `queue_failed_jobs_list` for the job class with
the most failures (or the one you named), then `queue_failed_job_show` for the newest failure, and `logs_search` around
that time when the Gate allows it.

## `triage_recent_errors`

"Group the recent errors in the logs by cause, with counts and a likely cause for each." Arguments: `since` (as
above), and `channel`, one of `logs.channels` (default: the first). It calls `logs_recent_errors`, then `logs_search` for each
of the three largest groups, to see the full entries and whether the error also happened before the window. It reports
a table: the error, the count, first seen, last seen, and a one-line guess at the cause.

## The audit

Every `prompts/get` is audited, also for a hidden or unknown prompt, as a `prompt_get` entry (`tool` is `null`;
`details.prompt` names the prompt). A refused call has the reason `unknown_prompt`, `prompt_tool_denied` (with
`details.tool`), `no_principal` or `gate_error`. Refused and denied `prompts/get` count against the 120-a-minute
threshold of denied calls. See [Audit](audit.md).

## Write your own prompt

A prompt extends `SinaSaeedi\RuntimeMcp\Prompts\Contracts\RuntimePrompt`:

```php
namespace App\RuntimeMcp\Prompts;

use SinaSaeedi\RuntimeMcp\Prompts\Contracts\RuntimePrompt;
use SinaSaeedi\RuntimeMcp\Prompts\PromptArgument;
use SinaSaeedi\RuntimeMcp\Prompts\PromptContext;
use SinaSaeedi\RuntimeMcp\Prompts\PromptInput;

final class CheckOrderSync extends RuntimePrompt
{
    public function name(): string
    {
        return 'check_order_sync';
    }

    public function title(): string
    {
        return 'Check the order sync';
    }

    public function description(): string
    {
        return 'Check that an order reached the ERP, with read-only tools.';
    }

    public function arguments(PromptContext $context): array
    {
        return [
            new PromptArgument('order', 'The order number, for example A-1234.', required: true, rules: ['regex:/^[A-Z]-[0-9]{1,10}$/D']),
        ];
    }

    public function tools(): array
    {
        return ['order_status_from_erp', 'logs_search'];
    }

    public function message(PromptInput $input): string
    {
        return "On the `{$input->context->environment()}` environment, call `order_status_from_erp` with order "
            ."`{$input->get('order')}`. If its state is not `shipped`, call `logs_search` with `contains` set to the "
            .'order number. '.self::RULES.' '.self::REPORT;
    }
}
```

Register it:

```php
'prompts' => [App\RuntimeMcp\Prompts\CheckOrderSync::class],
```

- **The message is fixed text plus the validated arguments**, never data the prompt reads itself. A prompt must not
  use the database, the logs, the queues, the files, the cache or the HTTP client. `PromptContext` gives it the facts
  it may use: `environment()`, `appName()`, `modelAliases()`, `logChannels()` and `allows($tool)`.
- **Arguments.** Every value is a string of at most 200 characters. Add Laravel rules in `rules`, and end every regex
  with `/D` (without it, `$` also matches before a final line break). Use `allowed` for a fixed list of values (an alias,
  a channel), never an `in:` rule text: a value with a comma would split it.
- The argument values pass through the redaction engine before they go into the text.
- **`tools()`** lists every tool the prompt needs. The prompt shows only when the Gate allows all of them. An empty
  list never shows.
- The constructor runs on every request (also `prompts/list`): inject services, read nothing.

The boot rules for `prompts` (see [Doctor](doctor.md#boot-rules)): `prompts.class` (each entry extends
`RuntimePrompt`), `prompts.name` (lower snake case, at most 64 characters), `prompts.unique` (no two prompts share a
name), and `prompts.tools`, a warning when a prompt needs a tool that is not registered, or names no tool, so it never
shows.

A class in `prompts` that PHP cannot load is a fatal error at boot, as for `tools`: see
[Custom tools](custom-tools.md#what-runs-at-every-boot).

**A built-in prompt and a custom tool.** A custom tool may use the name of a built-in tool whose plugin is off. A
built-in prompt that names that tool then opens with your tool, for example `health_check` with a custom
`queue_overview` while the `queue` plugin is off.

Test a prompt with the [test kit](testing.md).
