# Redaction

Redaction removes **known secret formats** from text. It is not a PII filter and it does not hide columns. To hide a
column, add it to `database.masked_columns` and re-run the role SQL (see [The read-only role](read-only-role.md)).
`masked_columns` and the database grants are the only way to hide a column.

One engine runs on every tool result, on every audit params entry, on every progress message and on the arguments of
a prompt. The built-in patterns are always on, in every environment: no setting turns one off.

## The built-in formats

Each match is replaced by a typed marker, so the agent knows that something was removed.

| Marker | What it matches |
|---|---|
| `[redacted:private_key]` | A PEM private key block (`-----BEGIN … PRIVATE KEY-----` to its END line), also one cut off before its END line |
| `[redacted:jwt]` | A JSON Web Token: three base64url segments, the first two starting with `eyJ` |
| `[redacted:aws_access_key]` | An AWS access key ID (`AKIA…` or `ASIA…`, 16 more characters) |
| `[redacted:stripe_key]` | A Stripe live secret or restricted key (`sk_live_…`, `rk_live_…`) |
| `[redacted:github_token]` | A GitHub token (`ghp_`, `gho_`, `ghs_`, `github_pat_`) |
| `[redacted:slack_token]` | A Slack token (`xox?-…`) |
| `[redacted:anthropic_key]` | An Anthropic API key (`sk-ant-…`) |
| `[redacted:openai_key]` | An OpenAI API key (`sk-…`) |
| `[redacted:runtime_mcp_key]` | A key of this package (`rmcp_…`) |
| `[redacted:bearer]` | Any other token after `Bearer` (also a Sanctum token, `<id>|<token>`). The word `Bearer ` stays. |
| `[redacted:password]` | The password in a URL, `scheme://user:pass@host`. The scheme, the user and the `@` stay. |

The patterns run in this order, the most specific first: a JWT or a known key after `Bearer` gets its own marker,
and only an opaque token gets `bearer`. They also find a secret inside JSON text with escaped slashes (`\/`), also
when that text was encoded again.

A long order number, a card number, a UUID or a hash stays visible: the engine looks for known formats only.

## The other markers

| Marker | When |
|---|---|
| `[redacted:custom]` | A match of one of your `extra_patterns` given as a plain string |
| `[redacted:unscannable]` | A string the regex engine could not scan (for example a very large one) is replaced as a whole |
| `[redacted:unsupported_value]` | A value that is not plain data, or that is nested more than 64 levels deep |
| `[redacted:payload]` | The serialized job data of a failed job (`queue_failed_job_show`) |

A marker of your own type, `[redacted:<type>]`, comes from an `extra_patterns` entry with a `type`.

## Your own patterns: `redaction.extra_patterns`

Add patterns for secrets of your own format. They run after the built-in ones and can only add.

```php
'redaction' => [
    'extra_patterns' => [
        '/\bACME-[0-9A-Z]{24}\b/',                                  // marker [redacted:custom]
        ['pattern' => '/\binv_[a-z0-9]{32}\b/', 'type' => 'invoice_token'], // marker [redacted:invoice_token]
    ],
],
```

- An entry is a regex string, or an array with exactly the two keys `pattern` and `type`.
- `type` must match `/^[a-z][a-z0-9_]{0,31}$/`.
- The regex replaces its whole match. To keep a prefix, use `\K` or a lookaround, as the built-in `bearer` and
  `password` patterns do.
- Do not use the `/u` modifier: a log line with invalid UTF-8 would make the pattern fail.
- **A bad entry makes every tool call fail until it is fixed.** Run `php artisan runtime-mcp:doctor`: its
  "Redaction patterns" line names the entry by its position (not a string or a `{pattern, type}` array; the regex does
  not compile; a bad `type`).

## What redaction does not do

- It does not find a secret that has no known format, for example a plain password in a log message. A value that
  your app wrote into a log line or an exception message is shown, redacted only when it matches a known format.
- It does not mask columns. `db_query` and `model_show` rely on the database grants.
- Keys of a JSON object are kept. When a key itself holds a known secret (a JSON log context), `logs_search` shows the
  whole context as its redacted JSON text.
- A text that the package cuts before it redacts can keep part of a secret that runs across the cut. The tools read a
  little past each cut to avoid this; the limits are listed in the [threat model](threat-model.md#known-limits-found-while-building-v100).
