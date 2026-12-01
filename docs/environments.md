# Environments

Teams run the same app on several servers (dev, staging, production) and test on dev or staging first. The package
treats each server on its own.

## One endpoint per server

- Each server runs its own copy of the package, with its own `.env`, keys and audit log. The package never connects
  to another server, and there is no hub endpoint.
- **The client holds the list.** Add one MCP server per environment to your client, for example `myapp-staging` and
  `myapp-production`. `install`, `key` and `token` print the client command with the environment in the server name
  (see [Clients](clients.md)). The client can then use different permission settings for each server.
- Settings per server come from each server's `.env`. There is no profile system.
- Keys are per server: a key made for staging does not work on production, unless you add its hash there too.

**The agent always knows where it is.** The MCP server name is `<app name> (<environment>)`, the server instructions
say "You are connected to the `<environment>` environment of `<app name>`.", every result envelope has the
`environment` field, and every audit entry has it too.

## Strict and relaxed

The environment is `app()->environment()` (`APP_ENV`). Only the names in `environments.relaxed` are relaxed; every
other name is strict: `production`, and also `staging`, `uat` or a new `prod-eu`. Staging often holds real data, so it
is strict by default.

```php
'environments' => [
    'relaxed' => ['local', 'testing'], // every other environment is strict
],
```

To relax a dev server, add its name, for example `['local', 'testing', 'dev']`, by choice.

An empty `APP_ENV` (or only spaces) is not in the list, so it is strict, and it fails the boot rule
`environment.name`: the server name would be `MyApp ()`, and the agent could not tell this server from the others.

**What relaxed changes, and nothing else:**

| Rule | Strict environment | Relaxed environment |
|---|---|---|
| A boot validation failure | The endpoint stays off, one `critical` log line, an event | An exception at boot |
| `database.connection` unset, or the same as the default connection | A boot validation failure | A warning in the log and in `doctor` |
| A `doctor` privilege check of the read-only role fails | A Fail, exit code 1 | A warning, exit code 0 |

**Never relaxed:** auth, default-deny Gates, the secret patterns, the audit, and the human approval that write tools
will need. No setting and no environment turns one of them off.

**The relaxed fallback to the default connection.** In a relaxed environment (`local` and `testing` by default), an
unset `database.connection`, or one that names the default connection, is only a warning, and the tools that read the
database then use the default connection, so the column grants and `masked_columns` do not apply there. The read-only
transaction still applies. In a strict environment the package never runs a query on the default connection: the
database tools answer `unavailable` instead.

## Turn the endpoint on

```dotenv
RUNTIME_MCP_ENABLED=true
```

Write exactly `true`. Any other value, `1` included, keeps the endpoint off. A `path` or `middleware` value of the
wrong type also keeps it off.

## A bad config

Boot validation reads config only, on every boot while `RUNTIME_MCP_ENABLED` is true (see the rule list in
[Doctor](doctor.md#boot-rules)).

- **In production** (any strict environment), a bad config turns the endpoint off and logs one `critical` line ("Runtime
  MCP is off: the security config is not valid. Run php artisan runtime-mcp:doctor."), at most once per 10 minutes per
  set of problems, per server. The rest of your app keeps running. The throttle writes small files to
  `storage/framework/cache/runtime-mcp`.
- **In `local` and `testing`**, a bad config throws at boot, so you see it at once, and stops every artisan command
  except `runtime-mcp:doctor`. To run another command, set `RUNTIME_MCP_ENABLED=false`, then fix the config.
- Run `php artisan runtime-mcp:doctor` in your deploy script to stop a bad release before it goes live.
- To page someone, listen for `SinaSaeedi\RuntimeMcp\Audit\Events\BootValidationFailed`. It carries `environment`
  and `issues` (each issue has the rule id and its message). It is dispatched once the app has booted, with the same
  throttle.
- A STDIO-only setup needs `RUNTIME_MCP_STDIO_PRINCIPAL` and no keys; the HTTP endpoint then stays off.
- After a config change, rebuild the route cache (`php artisan route:cache`): a route cached while the config failed
  is missing, and a route cached before still answers 404 while the config fails.
