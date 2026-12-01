# Catalog

An optional tool catalog: every tool sits behind `laravel/mcp`'s two meta-tools, `search_tools` and `execute_tools`, so
the agent loads the tool list only when it needs it. It is off by default.

```php
'catalog' => [
    'enabled' => false, // true = every tool sits behind search_tools and execute_tools
],
```

Here a "batch" is the list of calls inside one `execute_tools` call. It is not a JSON-RPC batch: the server answers
no JSON-RPC batch at all.

Only the bool `true` turns it on; any other value keeps it off, and `doctor` fails for a value that is not `true` or
`false`.

## When to turn it on

When a server has many tools (yours, wrapped ones and the package's) and the client loads every tool into the agent's
context. Claude Code already defers MCP tools on its side, so the catalog is for clients that do not.

## What the agent sees

- `tools/list` shows only `search_tools` and `execute_tools`.
- `search_tools` lists only the tools that the Gate allows for this principal.
- `execute_tools` runs one or more tool calls in one `tools/call` request. It is `laravel/mcp`'s tool: it has the
  open-world annotation (`#[IsOpenWorld]`), no envelope `outputSchema` and no label line, and it answers over SSE,
  also without a `progressToken`.
- **A direct call of a tool name still works** with the catalog on.
- The names `search_tools` and `execute_tools` are reserved: a custom or wrapped tool with one of them fails the boot
  rule `tools.reserved`.

## Every inner call is guarded

- **Every inner call of `execute_tools` runs the full pipeline** (Gate, rate limits, read-only transaction, redaction,
  output cap) and writes its own audit entry. The outer `search_tools` and `execute_tools` calls are audited too.
- `laravel/mcp` refuses an inner call to a hidden tool before the package's pipeline can see it. So the package checks
  the requested names first, and writes a denied audit entry (with `details.via: execute_tools`) for each hidden or
  unknown name.
- **A denied inner call stops the rest of that batch:** `execute_tools` stops at the first error. Send the remaining
  calls again, in a new batch without the denied one.
- Inside `execute_tools`, the text copy of each envelope is dropped; the structured result stays.

In the audit: the outer `execute_tools` entry keeps `params.names` (the inner tool names) and `details.inner_calls`;
see [Audit](audit.md#fields).

## The cap in use

`mcp.tool_search.*` is the app's config, from `laravel/mcp`: the package reads it and never changes it.

- `mcp.tool_search.max_output_bytes` caps the whole output of one `execute_tools` call (`laravel/mcp`'s default
  65,536, at least 256).
- `mcp.tool_search.max_tool_calls` caps the number of calls in one batch (at least 1).
- With the catalog on, the package's output cap is the lower of `output.max_bytes` and
  `mcp.tool_search.max_output_bytes` minus 2,048, at least 1,000, so one result fits the batch. `doctor`'s **Catalog**
  line shows the cap in use ("The catalog is on: tools/list shows only search_tools and execute_tools. The cap in use
  is … bytes (…)."), and warns when it is small.
- A very long `app.name` can push one result over the batch limit.

## Progress inside the catalog

With `laravel/mcp` before 1.2.1, the progress notifications of inner calls arrive after the batch; from 1.2.1 inner
calls send none. See [Progress](progress.md).

## Testing

In the [test kit](testing.md), a server with the catalog on lists only the two meta-tools, so `assertNotListed()`
passes for every tool name: a "stays hidden" test proves nothing there.
