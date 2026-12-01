# Wrapped tools

Your team writes tools the official way (`php artisan make:mcp-tool`). `wrapped_tools` lets such a `laravel/mcp`
tool run on this server behind the guard pipeline: the Gate, the rate limits, the read-only transaction, redaction,
the output cap and the audit.

Wrap a tool when it already exists for your own `laravel/mcp` server and you want an agent to use it on a deployed
server under this package's limits. For a new tool, a [custom tool](custom-tools.md) gives you more (progress, the
envelope from the start, `make-tool` and its test).

## The config entry

```php
'wrapped_tools' => [
    ['class' => App\Mcp\Tools\OrderLookup::class, 'name' => 'app_order_lookup', 'tier' => 'read_sensitive', 'open_world' => false],
],
```

- `class`: a concrete `Laravel\Mcp\Server\Tool` with a `handle()` method. A tool of `laravel/mcp` or of this package
  cannot be wrapped.
- `name`: the package's name rule (lower snake case, at most 64 characters). `laravel/mcp`'s default names use
  dashes, so you give one here.
- `tier`: `read` or `read_sensitive` only.
- `open_world`: `true` when the tool calls an external system.
- Each entry has exactly these four keys. Each needs a Gate `runtime-mcp.<name>`.

The boot rules `wrapped_tools.entry`, `.class`, `.name`, `.tier`, `.open_world`, `.renders_app` and `.description`
check the entries (see [Doctor](doctor.md#boot-rules)).

## What changes for the tool

- **Changed:** its name, its title, its tier, the Gate, its annotations and its `outputSchema` (the package's
  envelope), and its result, which becomes the envelope's `data`.
- **Kept:** its `handle()`, its `schema()`, its own validation, and its own `shouldRegister()`.
- Its text and structured output become `data`. **Content that is not text** (an image, audio, a blob, a resource
  link) is left out, and the result is `partial` with a note ("1 non-text item (an image, audio, a blob or a link) was
  left out; this server returns text only."). So it never bypasses redaction.
- `Response::error()` becomes `unavailable` with "The tool returned an error: …".
- A tool with `#[RendersApp]` (an MCP App) is refused at boot: MCP Apps are not supported.
- **The tool's own annotations** (`#[IsDestructive]`, `#[IsReadOnly]`) are ignored, so read the tool before you give
  it a read tier.
- **Its `shouldRegister()`** still applies, and the package Gate applies too. A call that the tool's own
  `shouldRegister()` refuses is denied and audited as `not_available`.
- **`$request->user()` is `null`** inside a wrapped tool: the package never sets Laravel's auth guards. Use the Gate,
  with `auth.link_users` or Sanctum for a `User`.
- **A `Generator`'s notifications are not sent.** For progress, write a custom tool with `$input->progress()`.
- **The tier is your claim**, as for custom tools. The read-only transaction blocks database writes on the default
  connection and on each connection in `read_only_transactions.connections`; a write through another connection is
  not blocked, and neither is an HTTP or SOAP call.

## The code that runs at every boot

Boot validation runs on every boot of the app while `runtime-mcp.enabled` is true, so under PHP-FPM on every web
request. It builds each wrapped tool and runs its `__construct()`, `description()` and `schema()`. `laravel/mcp`
itself runs `schema()` only for `tools/list`, and its stub says nothing about this.

**`__construct()`, `description()` and `schema()` run at every boot: no database query, no I/O.** An enum read from
the database in `schema()` adds that query to every request, outside the read-only transaction.

## `shouldRegister()` and the request

`shouldRegister()` runs for `tools/list` (no arguments) and again for each call, before the call's arguments are
bound (inside a progress stream it sees an empty request). **Decide from config, the container or a feature flag,
never from the call's arguments. `$request->user()` is `null`; use the Gate for who may call it.**

## The description

`doctor` warns (`wrapped_tools.description`) when a wrapped tool has no `#[Description]`, keeps the `make:mcp-tool`
stub's text ("A description of what this tool does."), or has a blank one. Add a description, so the agent knows
when to use the tool.

## Test it

The [test kit](testing.md) runs a wrapped tool through the same pipeline: `RuntimeMcp::test()->as('sina')->call('app_order_lookup', [...])`.
`assertToolContract()` is for `RuntimeTool` classes only; a wrapped tool keeps its own validation, so test it with
`call()`.
