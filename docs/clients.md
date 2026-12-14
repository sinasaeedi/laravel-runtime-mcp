# Clients

How an MCP client connects to the endpoint, which protocol versions it may speak, and how to check the endpoint.

## Claude Code

`php artisan runtime-mcp:key <name>` (and `install`, and `runtime-mcp:token <email>`) prints the command to run on
your own machine:

```bash
claude mcp add --transport http myapp-staging https://staging.example.com/mcp --header "Authorization: Bearer rmcp_…"
```

- **The server name** is `slug(APP_NAME)-slug(APP_ENV)`, for example `myapp-staging`: only `a-z`, `0-9` and `-`. Two
  environments whose names differ only by symbols (`prod.eu`, `prodeu`) get the same name: pick distinct names. An
  app name or environment of only symbols becomes `app` or `env`.
- **The URL** is `APP_URL` plus `runtime-mcp.path`. With no `APP_URL`, the command shows `https://<your-host>` and
  warns: replace it with the address of the server.
- The command also warns when the endpoint is off on that server, or when `runtime-mcp.path` is not valid.
- **The quoting is for a POSIX shell** (bash, zsh). The command is plain in the usual case; when it holds single
  quotes (an unusual `APP_URL` or `sanctum.token_prefix`), PowerShell and `cmd` need the URL and the header in their
  own quoting.

Add one server per environment: `myapp-staging`, `myapp-production`. Your client can then use different permission
settings for each. See [Environments](environments.md).

The built-in prompts show as slash commands, for example `/mcp__myapp-production__investigate_failed_jobs`. See
[Prompts](prompts.md).

## Other MCP clients

Any client that speaks Streamable HTTP works with the same two values: the URL, and the header
`Authorization: Bearer <your key or token>`. In a client with a JSON config file, add a server with that URL and that
header; the client's own docs give the exact format.

A local agent can also start the server through Artisan over STDIO: see [Auth and Gates](auth-and-gates.md#stdio).

## Supported protocol versions

| Version | How |
|---|---|
| `2026-07-28` | per-request `_meta`, and `server/discover` |
| `2025-11-25`, `2025-06-18`, `2025-03-26` | the `initialize` handshake |

A client that sends an older version (for example `MCP-Protocol-Version: 2024-11-05`) gets HTTP 400 with code
`-32022`. The list comes from `laravel/mcp` (`2025-03-26` from v1.1.0; the package needs v1.2.1 or later) and can grow with a later `laravel/mcp`
release; the package has no protocol-version logic of its own.

- A request with the `_meta` keys `io.modelcontextprotocol/protocolVersion` and
  `io.modelcontextprotocol/clientCapabilities` is a `2026-07-28` request; it must then send the `MCP-Protocol-Version`,
  `Mcp-Method` and `Mcp-Name` headers.
- The server keeps no session (no `MCP-Session-Id`): each POST holds one JSON-RPC message, so requests can go to any
  app instance.
- **A JSON-RPC batch is not answered**: `laravel/mcp` treats a JSON array as a notification. (The tool catalog's
  `execute_tools` is not a JSON-RPC batch; see [Catalog](catalog.md).)
- The server answers only `initialize`, `ping`, `server/discover`, `tools/list`, `tools/call`, `prompts/list` and
  `prompts/get`. No resources, resource templates, completions, subscriptions or MCP Apps.
- `tools/list` and `prompts/list` depend on who is asking, so their cache hints say `cacheScope: private` and
  `ttlMs: 0`.

## Check your endpoint

**From your own machine**, with the MCP Inspector. `runtime-mcp:key` and `runtime-mcp:token` print the values:

```text
npx @modelcontextprotocol/inspector
→ Transport: Streamable HTTP · URL: https://staging.example.com/mcp · Header: Authorization: Bearer rmcp_…
```

The inspector runs on your machine, not in the package. Choose the Streamable HTTP transport, the URL and the header.
A working endpoint lists only the tools your Gates allow for that key.

**For a local app only**, `laravel/mcp`'s own command:

```bash
php artisan mcp:inspector mcp
```

The argument is the route path without its leading `/`, so `mcp` for the default `path`; for the STDIO server it is
`runtime-mcp` (which needs `RUNTIME_MCP_STDIO_PRINCIPAL`). Use it on your own machine only: it turns off TLS checks.

## The size of a result

The MCP spec asks for a text copy of each structured result, so a result travels two times. The decoded result is at
most `2 × max_bytes + 1,024` bytes. JSON escaping on the wire can make the bytes up to about 4 × `max_bytes`. With the
default `output.max_bytes` of 100,000, that is a decoded result of at most 201,024 bytes. See
[Limits](limits.md#the-size-of-a-result).

## Progress

A client that sends `_meta.progressToken` gets progress notifications from the long tools over SSE. See
[Progress](progress.md).
