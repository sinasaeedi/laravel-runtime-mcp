# Runtime MCP documentation

A safe, read-only MCP server for your running Laravel app. The server enforces the limits, not the agent. Start with
[Install](install.md); a reviewer starts with the [threat model](threat-model.md).

## Set it up

- [Install](install.md): from `composer require` to the first answer, and what `install` prints.
- [Config](config.md): every key of `config/runtime-mcp.php`.
- [Doctor](doctor.md): what `runtime-mcp:doctor` checks, its exit codes, and the boot rules.
- [Environments](environments.md): one endpoint per server, strict and relaxed, and what a bad config does.
- [The read-only role](read-only-role.md): the role SQL, why column grants, and the read-only connection.
- [Auth and Gates](auth-and-gates.md): API keys, Sanctum tokens, STDIO, and the Gates for each tool.
- [Host and Origin](host-and-origin.md): `allowed_hosts`, `allowed_origins`, proxies, and your own network rules.
- [Clients](clients.md): Claude Code and other clients, protocol versions, and how to check your endpoint.

## Use it

- [Tools](tools.md): every tool with its tier, ability, release, input, output and notes.
- [Plugins](plugins.md): the five base plugins, and how a plugin turns on.
- [Logs](logs.md): the supported log setups, also in Docker and Kubernetes.
- [Prompts](prompts.md): the built-in playbooks, and how to add one.
- [Progress](progress.md): progress notifications, and SSE behind proxies.
- [Limits](limits.md): rate limits, the output cap, and the size of a result.
- [Redaction](redaction.md): the secret formats that are removed, and your own patterns.
- [Audit](audit.md): the fields, the reason codes and the events.

## Extend it

- [Custom tools](custom-tools.md): your own tools, and what the read-only transaction blocks.
- [Wrapped tools](wrapped-tools.md): official `laravel/mcp` tools behind the guard pipeline.
- [Testing](testing.md): the test kit for your own tools and prompts.
- [Catalog](catalog.md): every tool behind `search_tools` and `execute_tools`.

## Review it

- [Threat model](threat-model.md): each threat, its controls with their tests, and what stays outside the package's
  control.
- [Replay on real data](replay-on-real-data.md): why there is no Tinker tool, and what to do instead.
- [FAQ](faq.md)
- [Security test inventory](../tests/Security/README.md): every security promise and the tests that prove it.
- [Recording the README GIF](assets/README.md)

These pages describe v1.0.0. Later releases (Activity Log, Horizon, Pulse, Filament, a write tier with a human
approval for every write, and more) are planned, not in this release.
