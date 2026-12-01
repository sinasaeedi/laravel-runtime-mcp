# Audit

Every tool call is audited: allowed, denied and failed calls, calls to an unknown tool, and the outer `search_tools`
and `execute_tools` calls of the [catalog](catalog.md). So is every `prompts/get`, also for a hidden or unknown
prompt, and every request that the HTTP layer rejects. No setting and no environment turns the audit off.

**The audit never stores what a tool returned.** It stores the params, after redaction, and params can hold PII,
such as an email address inside SQL text. Set `audit.days` with that in mind.

**If the audit log cannot be written, the tool returns an error instead of its result** ("The audit log is not
available, so the result is withheld."). A rejected request still gets its 401 or 403.

## Where it is written

The `runtime-mcp` log channel (`audit.channel`). The package registers it as a daily channel of JSON lines in
`storage/logs` (level `info`, Monolog's `JsonFormatter`), unless your app defines a channel with that name.
`audit.days` (default 90) is its retention. A bad `audit.channel` or `audit.days` falls back to `runtime-mcp` and 90,
and an `audit.channel` that names a channel that drops every entry (Laravel's `null`) falls back too. No value turns
the audit off, and `days = 0` is not "keep forever".

Each entry is one log message, `runtime-mcp.<kind>`, with the entry as its context. The level is `info` for an allowed
call that succeeded, `warning` for a denied call and a rejected request, and `error` for a failed call.

## Fields

| Field | Content |
|---|---|
| `kind` | `tool_call`, `request_rejected` or `prompt_get` |
| `timestamp` | ISO 8601 with the offset, in the app timezone |
| `environment` | the environment name, always present |
| `principal` | the key name, or `user-<id>` for a Sanctum token; `null` when the request was rejected before a key matched |
| `user_id` | the linked user's key (`auth.link_users`) or the Sanctum token's owner; else `null` |
| `auth_method` | `api_key`, `stdio`, `sanctum`, or `testing` (the [test kit](testing.md), with the test request's IP) |
| `ip` | the request IP; `null` for STDIO |
| `client` | `name` and `version` of the MCP client, when it sent them |
| `tool` | the tool name, cut to 255 characters (for an unknown tool, the name the agent sent); `null` for a rejected request and for `prompt_get` |
| `params` | the arguments after redaction, capped (see below) |
| `decision` | `allowed` or `denied` |
| `reason` | why it was denied, as a stable code (below); `null` when allowed |
| `outcome` | `success` or `error`; `null` when denied |
| `error_class` | the exception class when `outcome` is `error`; never the message, which can hold data |
| `duration_ms` | the time of the whole pipeline |
| `row_count` | the rows or entries the tool returned, when the tool counts them |
| `output_bytes` | the size of the result sent to the agent |
| `details` | extra facts of one kind of entry, never a credential and never result data, each value cut to 255 characters |

`details` keys in use:

| Key | When |
|---|---|
| `scheme` | a rejected request: the scheme word of the `Authorization` header (`Bearer`, `Basic`, `none`), never the credential |
| `host`, `forwarded_host` | a `bad_host` rejection: the name that was checked |
| `origin` | a `bad_origin` rejection |
| `prompt`, `tool` | a `prompt_get` entry: the prompt name (cut to 64 characters), and for `prompt_tool_denied` the tool that was denied |
| `via` | `execute_tools`, on the denied entry of a hidden or unknown inner tool name |
| `inner_calls` | the outer `execute_tools` entry: the number of inner calls |

The outer `execute_tools` entry keeps `params.names` (the inner tool names) instead of the inner arguments; each
inner call writes its own `tool_call` entry with its own params.

**The params cap.** Params are redacted, then capped at 16,384 bytes of JSON: first each string over 1,024 bytes is cut
("…[truncated … bytes]"), and when that is not enough the whole value becomes
`{"_truncated": "[params of … bytes over the 16384-byte cap]"}`. Past 120 denied calls of one principal in one minute,
a denied entry keeps no params ("[params omitted: more than 120 denied calls in 1 minute]"), so one key cannot fill
the disk through the audit. Refused and denied `prompts/get` count against the same threshold.

## Reason codes

The codes are stable: a later release adds codes and never renames or removes one, so you can alert on them.

| Code | Where | Meaning |
|---|---|---|
| `missing_credentials` | HTTP | no `Authorization` header |
| `blank_credentials` | HTTP | `Bearer` with nothing after it |
| `unsupported_scheme` | HTTP | another scheme than `Bearer` |
| `unknown_key` | HTTP | the key matches no pair in `RUNTIME_MCP_API_KEYS` |
| `linked_user_missing` | HTTP | the key is linked in `auth.link_users`, and the user cannot be found |
| `unsupported_auth_driver` | HTTP | `auth.driver` is not one this version knows |
| `bad_host` | HTTP | the `Host` (or the trusted forwarded host) is not allowed |
| `bad_origin` | HTTP | the `Origin` header is not allowed |
| `unknown_token` | HTTP, Sanctum | no token matches |
| `token_expired` | HTTP, Sanctum | the token's `expires_at`, or `sanctum.expiration`, has passed |
| `token_missing_ability` | HTTP, Sanctum | the token has no exact `runtime-mcp` ability (a `*` token gets this) |
| `token_owner_invalid` | HTTP, Sanctum | the token's owner is missing or is not the app's user model in its table |
| `token_lookup_failed` | HTTP, Sanctum | the token lookup failed: the database or the token model is broken, not the token |
| `no_principal` | pipeline | no authenticated principal reached the tool |
| `no_gate` | pipeline | the app defines no Gate for the tool (default deny) |
| `gate_denied` | pipeline | the Gate said no |
| `gate_error` | pipeline | the Gate threw; the server log names the cause |
| `rate_limited` | pipeline | a rate limit was reached |
| `rate_limit_unavailable` | pipeline | the rate limits could not be checked (the cache is down), so the call was not run |
| `unknown_tool` | pipeline | no tool of that name is registered |
| `policy_denied` | tool | a model's `view` Policy said no (`model_show`) |
| `not_available` | tool | a wrapped tool's own `shouldRegister()` refused the call |
| `unknown_prompt` | `prompts/get` | no prompt of that name |
| `prompt_tool_denied` | `prompts/get` | the Gate denies a tool the prompt needs; `details.tool` names it |

A prompt can also be refused with `no_principal` or `gate_error`.

The notes the agent gets for a pipeline denial:

| Code | Note |
|---|---|
| `no_principal` | No authenticated principal. |
| `no_gate` | Access denied: the app defines no Gate `…`, so this tool is off (default deny). |
| `gate_denied` | Access denied: the Gate `…` does not allow this principal. |
| `gate_error` | Access denied: the Gate `…` failed. The server log names the cause. |
| `rate_limited` | Rate limit reached: … for …. Try again in … seconds. |
| `rate_limit_unavailable` | Rate limits could not be checked (cache unavailable), so the call was not run. |
| `not_available` | Access denied: the tool itself says it is not available for this request. |

A call to an unknown tool name gets a JSON-RPC error (code `-32602`, "Tool […] not found."), as `laravel/mcp`
answers it, and is audited as `unknown_tool`. A caller can tell a hidden tool from an unknown name; both are audited.

A rejected HTTP request always gets the same 401 (or 403 for a host or an origin): the reason is only in the audit.

**Sanctum tokens with UUID keys.** With a string key type (a UUID), the id part of a token (`<id>|<token>`) is not
checked for digits, as in Sanctum. On PostgreSQL, a malformed UUID on a `uuid` column then makes the lookup throw, and
the request is rejected as `token_lookup_failed`: the request is refused, but it counts as an outage. Expect such
entries when someone sends a bad token, and alert on many of them, not on one.

## Events

Each entry is written first, then an event is dispatched with the stored entry (`$event->entry`, params already
redacted and capped):

| Event | When |
|---|---|
| `SinaSaeedi\RuntimeMcp\Audit\Events\ToolCalled` | an allowed call that succeeded (`info`) |
| `SinaSaeedi\RuntimeMcp\Audit\Events\ToolDenied` | a denied call (`warning`) |
| `SinaSaeedi\RuntimeMcp\Audit\Events\ToolFailed` | an allowed call that failed (`error`) |
| `SinaSaeedi\RuntimeMcp\Audit\Events\AuthFailed` | a request rejected at the HTTP layer (`warning`): auth, Host or Origin |

`ToolCalled`, `ToolDenied` and `ToolFailed` also carry `prompt_get` entries: a listener checks
`$event->entry->kind`. The events are plain classes, not queued: your listener decides. A listener that throws is
reported, and the call still answers.

A boot validation failure dispatches `SinaSaeedi\RuntimeMcp\Audit\Events\BootValidationFailed` (see
[Environments](environments.md#a-bad-config)).

**Forward denied calls to Slack**, for example:

```php
// app/Providers/AppServiceProvider.php, in boot()
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use SinaSaeedi\RuntimeMcp\Audit\Events\AuthFailed;
use SinaSaeedi\RuntimeMcp\Audit\Events\ToolDenied;

Event::listen(function (ToolDenied $event) {
    $entry = $event->entry->toArray();

    Log::channel('slack')->warning('Runtime MCP denied a call', [
        'environment' => $entry['environment'],
        'principal' => $entry['principal'],
        'tool' => $entry['tool'],
        'reason' => $entry['reason'],
    ]);
});

Event::listen(function (AuthFailed $event) {
    Log::channel('slack')->warning('Runtime MCP rejected a request', [
        'reason' => $event->entry->toArray()['reason'],
        'ip' => $event->entry->toArray()['ip'],
    ]);
});
```

## Known limits

- An app channel that Laravel cannot build falls back to Laravel's emergency log.
- A `stack` channel with `ignore_exceptions` hides write errors, so a failed write is not seen as one.
- A `MessageLogged` listener of your app that throws makes the write fail, so results are withheld.
- Your app's `Context` data and its `Log::shareContext()` values are added to each audit line, as to every log line.
  That is your app's choice: the package does not redact or remove them.
- Your own channel with a `level` above `info` drops the `info` entries (allowed, successful calls) with no error.
  `doctor` warns.
- Your own `runtime-mcp` channel with a `NullHandler` is used as it is. `doctor` fails.
- When the audit write fails, `report()` sends `AuditUnavailable` to your app's error log, and its previous (Monolog)
  message repeats the redacted entry and the `extra` data, under your app log's retention, not `audit.days`.
- Do not put the audit channel in `logs.channels`: an agent with `logs_search` would read every developer's calls
  (`doctor` warns).
