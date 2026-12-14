# Security policy

Laravel Runtime MCP lets an AI agent read a running Laravel app, so a security bug in it can matter on a production
server. Please report one privately, as described here.

## Supported versions

| Version | Security fixes |
|---|---|
| The latest `1.x` minor release | Yes |
| Older `1.x` minor releases | No: upgrade to the latest minor (a minor release never breaks the public API) |
| Before `1.0.0`: the latest `1.0.0-beta` | Yes, until `1.0.0` is released |

## How to report a vulnerability

Use GitHub's private vulnerability reporting: open the repository's **Security** tab and choose **Report a
vulnerability**, or go straight to
[the private report form](https://github.com/sinasaeedi/laravel-runtime-mcp/security/advisories/new). Only the
maintainer can see the report.

Do not open a public issue, discussion or pull request for a vulnerability, and do not post it anywhere else before a
fix is released.

Please include:

- The package version (`composer show sinasaeedi/laravel-runtime-mcp`), and your PHP, Laravel and database versions.
- The environment: `APP_ENV`, the auth driver, the web server (PHP-FPM, Octane, `php artisan serve`), and any proxy in
  front of the app.
- The steps to reproduce it, with the tool calls or HTTP requests. A config file with the secrets removed helps.
- What happened, what you expected, and the impact: what an agent or an attacker can do that it should not.

Never send a real API key, token, password or customer data. A fake or revoked value is enough.

## What counts as a vulnerability

Anything that breaks the package's main promise, that the server enforces the limits, not the agent. For example:

- A tool call that writes to the database, through the read-only connection, or through app code on a connection that
  the read-only transaction covers.
- A read of a column in `masked_columns` or a table in `denied_tables` through a database tool, on a correctly set up
  read-only role.
- A request that reaches a tool without a valid key or token, a `*` Sanctum token or a session cookie that is
  accepted, a Gate or Policy that is bypassed, or a Host or Origin check that lets a wrong value through.
- A secret in a known format (see [the redaction page](docs/redaction.md)) that reaches a tool result, an audit entry
  or a log line that the package writes, unredacted.
- A tool call, prompt or request that is not audited, or an audit entry that stores result data.
- An outbound network call from the package's own code.
- A bad security setting that leaves the endpoint open instead of turning it off.
- Request data that leaks between requests, for example under Octane.

## What does not count

The limits that the [threat model](docs/threat-model.md) documents: what each threat's "Outside this package's
control" part names, and the [known limits](docs/threat-model.md#known-limits-found-while-building-v100). For example:
data that the agent sends to its LLM vendor, writes to Redis, files or other systems from app code, your own custom and
wrapped tools, and a read-only role that you set up with more rights than `runtime-mcp:install` prints
(`php artisan runtime-mcp:doctor` checks it). If you are not sure, report it anyway.

## What happens next

We acknowledge reports within 7 days. Then we:

1. Confirm the problem, or explain why it is not one.
2. Agree a disclosure date with you, and keep you informed while we fix it.
3. Release a fixed version, and publish a GitHub security advisory that names the affected and the fixed versions. We
   request a CVE for it when it applies.

## Credit

We credit reporters by name in the advisory, unless you ask us not to.
