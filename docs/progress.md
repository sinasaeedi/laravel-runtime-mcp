# Progress

A long tool can tell the agent how far it has got, with MCP progress notifications.

## Which tools report

| Tool | Message |
|---|---|
| `logs_search` | "Searched 3 of 7 files (laravel-2026-10-01.log)." |
| `logs_recent_errors` | "Grouped 3 of 7 files (laravel-2026-10-01.log)." |

A message holds counts and file names, never log content. Each one passes through the redaction engine and is cut to
200 characters.

## How a client asks for progress

The client sends `_meta.progressToken` with the `tools/call` request. Send it as an integer, or as a string of at most
255 characters. Any other value, also a longer string, gets the normal JSON response with no progress: a token cannot
be cut, because the client matches it exactly.

- **Without a token**, a call answers with plain JSON, and no SSE stream is opened.
- **With a token**, the answer is an SSE stream (`text/event-stream`): the notifications first, then the result. A
  streamed answer is always HTTP 200; an error is inside the JSON-RPC message.
- **At most one notification per second, and at most 20 per call.** A fast search can send one or none.
- **Fewer reports than files.** A search that reaches its `limit` early or stops at the read budget reports fewer files
  than the total, and the result's `note` says what was read.
- **A start time.** When a search has a start time (`from`, or `since` for `logs_recent_errors`, which is 24 hours ago
  by default), it stops inside the first file that holds an older entry, and that file is not counted. So the last
  report can name fewer files than the total, and a `single` channel can send no report at all. The result's `files`
  and `note` say what was read.
- **Inside `execute_tools`** (the [catalog](catalog.md)): with `laravel/mcp` before 1.2.1, the notifications of the inner
  calls arrive only after the whole batch, because `laravel/mcp` collects them; from 1.2.1, `laravel/mcp` does not pass
  the token to the inner calls, so they send none.

Every stage of the guard pipeline still runs for a streamed call, in the same order; the tool runs inside a PHP
`Fiber`, so a report can go out before the result.

**A client that goes away.** During a streamed call the package sets `ignore_user_abort(true)`, so PHP does not stop
the call when the client goes away.

## SSE behind proxies

The package sends `X-Accel-Buffering: no`, which tells nginx not to buffer the stream. Some load balancers and proxies
still buffer SSE. Then the notifications arrive late, together with the result, which is the same. Turn buffering off
for the MCP path if you want live progress.

## Report progress from your own tool

```php
public function execute(ToolInput $input): ToolResult
{
    $files = $this->erp->exportFiles();

    foreach ($files as $i => $file) {
        $this->erp->check($file);
        $input->progress()->report($i + 1, count($files), "Checked {$file->name}.");
    }

    return ToolResult::ok(['checked' => count($files)]);
}
```

- `$input->progress()->report($done, $total, $message)` is safe to call without a token: then it does nothing.
- The message is redacted and cut to 200 characters, and must hold no app data: counts and names from your config.
- A wrapped `laravel/mcp` tool that returns a `Generator` sends no notifications: use a [custom tool](custom-tools.md)
  for progress.
