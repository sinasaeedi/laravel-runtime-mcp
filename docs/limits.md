# Limits

One agent must not flood the server, and one result must not flood the agent's context window.

## Rate limits

```php
'rate_limits' => [
    'per_principal' => '120,1', // agents send 10 to 20 queries in a burst
    'per_tool' => ['db_query' => '60,1'],
],
```

- A limit is `'attempts,minutes'`: `'120,1'` is 120 calls per minute.
- `per_principal` counts every tool call of one key (or one Sanctum token owner) on this server.
- `per_tool` counts the calls of one tool by one key. A tool not listed has no limit of its own.
- An investigation sends 10 to 20 queries in a burst, so the defaults allow that.
- A bad value never means "no limit": a bad `per_principal` gives `120,1`, a bad `per_tool` entry gives `60,1`, and
  `doctor` fails. An entry of `per_tool` that is not a tool name (lower snake case) limits nothing.

A call over a limit is denied with `rate_limited`: "Rate limit reached: … for …. Try again in … seconds."

**The cache store.** The counters live in Laravel's rate limiter cache: `cache.limiter`, or the default store.

- With the `database` store, every call writes to the `cache` table. That write runs before the read-only
  transaction, so it works.
- With the `array` store, each PHP process counts on its own: under PHP-FPM or Octane the limits do not hold. `doctor`
  warns in a strict environment.
- With the `null` store, or a store that is not in `cache.stores`, nothing is counted, and every tool call is denied.
  `doctor` fails.

**When the cache is down, every tool call is denied** with `rate_limit_unavailable` ("Rate limits could not be checked
(cache unavailable), so the call was not run."). The package fails closed: a count of 0 from a store that keeps
nothing is treated as a cache error too.

During a cache outage, each tool call writes two exception reports to your log (the rate limit and the audit's
denied-call counter). To keep fewer, sample them in `withExceptions()` with a `Lottery`:

```php
// bootstrap/app.php
use Illuminate\Support\Lottery;
use SinaSaeedi\RuntimeMcp\Security\RateLimiting\CounterNotStored;

->withExceptions(function (Exceptions $exceptions) {
    $exceptions->throttle(function (Throwable $e) {
        if ($e instanceof CounterNotStored || $e instanceof RedisException) {
            return Lottery::odds(1, 100);
        }
    });
})
```

Use the exception class of your cache's connection error in place of `RedisException`. A `Limit` does not help
here: it counts in the same cache, and Laravel reports the error when that cache fails.

**Denied calls in the audit.** Past 120 denied calls of one key in one minute, the key's denied calls are still
audited, but without params, so one key cannot fill the disk through the audit (see
[Audit](audit.md#fields)).

## The output cap

```php
'output' => ['max_bytes' => 100_000],
```

Every result is at most `output.max_bytes` bytes of envelope JSON (at least 1,000; a bad value gives 100,000 and a
`doctor` Fail). Over the cap, the package cuts in this order:

1. It drops items from the end of the main list (rows, entries, jobs). The note says how many: "The result was larger
   than … bytes; the last … of … … were omitted. Narrow the request."
2. When not even one item fits, it keeps the first one and cuts the longest strings ("…[cut … bytes]"): "The result
   was larger than … bytes; … bytes of long text were cut. Narrow the request."
3. As a last resort, it returns the start of the data's JSON as one string: "The result was too large to return as
   structured data; its JSON was cut after … of … bytes. Narrow the request."

When something is cut, `status` is `partial` and `truncated` says how many rows or bytes; when the tool could not
count, `truncated` stays `false` and the note gives the number.

With the [catalog](catalog.md) on, the cap is the lower of `output.max_bytes` and
`mcp.tool_search.max_output_bytes` minus 2,048 (at least 1,000).

## The size of a result

The MCP spec asks for a text copy of each structured result, so a result travels two times. The decoded result (the
label line, the text copy and `structuredContent`) is at most `2 × max_bytes + 1,024` bytes: that is what reaches the
model. JSON escaping on the wire can make the bytes up to about 4 × `max_bytes`: the JSON-RPC body escapes the text
copy again, and `laravel/mcp` escapes every `/`. The cap is not lowered to hide this.

## Other limits

Each tool bounds its own work, because PHP has no safe general timeout for code inside a worker:

| Limit | Where |
|---|---|
| The statement timeout, `database.statement_timeout_ms` (default 5,000 ms) | every query of the database tools, `model_show` and the failed-job tools |
| The row limit, `database.max_rows` (default 500), inside the database | `db_query` |
| The read budget, `logs.max_bytes` (default 200,000 bytes per call, at least 10,000) | `logs_search`, `logs_recent_errors` |
| A maximum count on every list (`limit`, relations, groups) | every tool; see [Tools](tools.md) |
| 20 progress notifications per call, one per second | see [Progress](progress.md) |
