# Auth and Gates

Two questions for every request: **who** is calling (auth), and **may** they use this tool (Gates). Both are checked
on the server, for every tool call. Nothing is exposed until you define a Gate for a tool.

## Choose an auth driver

One driver per server, in `auth.driver`:

| Driver | Choose it when |
|---|---|
| `api_key` (the default) | a small team, or STDIO. Each key lives in the server's `.env`, so a new developer needs an `.env` change and a redeploy. |
| `sanctum` | people join and leave often. A token lives in the server's own database, so you create and revoke it without a deploy. Needs `laravel/sanctum`. |

Every rejection gets the same response: HTTP 401 with one fixed body and the header
`WWW-Authenticate: Bearer realm="runtime-mcp", error="invalid_token"`. The reason is only in the audit
(`missing_credentials`, `blank_credentials`, `unsupported_scheme`, `unknown_key`, `linked_user_missing`,
`unsupported_auth_driver`, and the `token_*` codes; see [Audit](audit.md#reason-codes)). A browser `GET /mcp` without a
key is audited too.

## API keys

A key is 32 random bytes, shown as `rmcp_` plus base64url (48 characters in all). The prefix lets the redaction
engine and secret scanners find a leaked key. The server keeps only its SHA-256 hash.

```bash
php artisan runtime-mcp:key sina
```

It prints the key once, the new `RUNTIME_MCP_API_KEYS` value for this server's `.env` (the current pairs plus the new
one), the client command, a Gate example and the MCP Inspector hint:

```dotenv
RUNTIME_MCP_API_KEYS=sina:<sha256 of the key>,dana:<sha256 of her key>
```

- `RUNTIME_MCP_API_KEYS` holds `name:sha256hex` pairs, separated by commas. A pair that is not in this format turns
  the endpoint off (boot rule `api_keys.format`).
- A key name can use only letters, digits, `.`, `_` and `-`, at most 64 characters, and cannot start with `rmcp_`
  (that is the prefix of a key). The name is the principal: it is in every audit entry.
- **One key per developer, per server.** Each server has its own `.env`, so a key made for staging does not work on
  production, unless you add its hash there too.
- The compare is constant-time.
- If you use `config:cache`, run it again after you edit `.env`.

**Revoke a key.** To revoke it, remove its pair from `.env` and redeploy (run `php artisan config:cache` again if you
cache your config). A cached config keeps the old pair, and the key keeps working, until it is built again.

**Rotate a key.** Run `runtime-mcp:key` with the same name: it warns that a key of that name exists and prints a value
with both pairs. Switch the client to the new key, then remove the old pair and redeploy.

### Link a key to a user

```php
'auth' => [
    'link_users' => ['sina' => 'sina@example.com'],
],
```

A linked key acts as that `User`: the Gates and the Policies run for the user. The email is looked up through the
default guard's user provider. A missing user, or a link that is not an email string, rejects every call with that
key (`linked_user_missing`).

The default guard needs a user provider. With Sanctum's guard as the default (`'provider' => null`), every linked key is
rejected, and `doctor` says the user provider could not run.

### STDIO

For a local agent that starts the server itself:

```dotenv
RUNTIME_MCP_ENABLED=true
RUNTIME_MCP_STDIO_PRINCIPAL=local-dev
```

```bash
php artisan mcp:start runtime-mcp
```

The STDIO server runs as `RUNTIME_MCP_STDIO_PRINCIPAL` (a name like a key name, never a key). Unset, the STDIO server
does not start. No API key is needed for STDIO alone; the HTTP endpoint then stays off. When `mcp:start` fails because
the user lookup of a linked key fails (for example no `users` table), Laravel reports the exception, and the SQL of
its `QueryException` holds the linked email. Only STDIO, on the developer's machine, reports it; an HTTP request and
`doctor` never log it.

## Sanctum tokens

```php
'auth' => ['driver' => 'sanctum'],
```

```bash
php artisan runtime-mcp:token sina@example.com --days=90 --name=runtime-mcp
```

- The token has exactly one ability, `runtime-mcp`. **A `*` token and a session cookie never work here.** Sanctum's
  `createToken()` gives `['*']` by default, and an app often gives such tokens to its own users or API clients; those
  tokens must never open this endpoint.
- The request must carry `Authorization: Bearer <token>`. The package looks the token up with Sanctum's personal access
  token model. It never uses the `sanctum` guard, because that guard also accepts a browser session cookie.
- `--days` is 0 to 3650, default 90; `0` never expires (the command says "This token never expires. Delete it when the
  developer leaves."). `sanctum.expiration` also applies.
- The token's owner is the principal (`user-<id>`). The Gates and the Policies run for that `User`. `auth.link_users`
  does not apply.
- The owner must be the app's user model, in its table: a subclass with its own table is refused.
- The user model must use Sanctum's `HasApiTokens`.
- The user model and the token model may use two database connections only when both models name their connection;
  otherwise `runtime-mcp:token` refuses with exit code 1.
- The package updates the token's `last_used_at`, as Sanctum does.
- Each server has its own database, so a staging token does not work on production.

**Revoke a token.** The command prints the line:

```php
$user->tokens()->where('name', 'runtime-mcp')->delete();
```

**Your own `laravel/mcp` servers** are not changed by this package, and their tokens do not open this endpoint.

## Gates

Each tool's ability is `runtime-mcp.<tool name>` (the full list is in [Tools](tools.md)). **A tool with no Gate is
denied, and `tools/list` does not show it** (default deny). Define one Gate per tool:

```php
// app/Providers/AppServiceProvider.php, in boot()
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use SinaSaeedi\RuntimeMcp\Principal;

// An unlinked key: the Gate gets a Principal with the key name.
Gate::define('runtime-mcp.db_query', fn (Principal|User $who) => $who instanceof Principal && in_array($who->name, ['sina', 'dana'], true));

// A linked key or a Sanctum token: the Gate gets the User.
Gate::define('runtime-mcp.logs_search', fn (Principal|User $who) => $who instanceof User && $who->isEngineer());
```

- Type the Gate `Principal|User`. **A Gate typed only `User` denies every unlinked key**, and writes a warning to your
  log.
- With Sanctum, every principal is a `User`: `fn (User $user) => $user->isEngineer()`.
- **`Gate::before()` cannot open a tool that has no Gate.** The package checks that the Gate exists first.
- **With Spatie Permission (or any `Gate::before()` typed `User` or `Authorizable`), link each key to a user**
  (`auth.link_users`), or every unlinked key is denied. The same holds for a `Gate::after()` callback or a
  `GateEvaluated` listener that expects a `User`.
- The Gate is checked twice: `tools/list` hides a denied tool, and the pipeline checks the Gate again for every call.
  The second check is the control; hiding is a convenience.

**Policies.** `model_show` also runs the model's `view` Policy for the record, and for each related record. With no
Policy for the model, the tool's Gate decides alone.

**Prompts** have no Gate of their own: a prompt shows only when the Gate allows every tool it needs. See
[Prompts](prompts.md).
