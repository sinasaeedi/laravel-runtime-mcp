# Logs

`logs_search` and `logs_recent_errors` read the app's log files on the server that answers the request. This page
says which setups they support, how they read, and what they cannot see. The tool pages are in
[Tools](tools.md#logs_search).

## Supported setups

- **Drivers:** `single` and `daily` channels, and `stack` channels of them (at most 3 stacks deep). A channel with no
  file (`stderr`, `stdout`, `syslog`, `errorlog`, `slack`, `papertrail`, a `monolog` handler, `custom`, `monthly`) is
  `unavailable` with a note, never an empty result.
- **Formats:** Laravel's default line format, or Monolog's `JsonFormatter`. A channel with another formatter (also a
  `JsonFormatter` subclass) is not read.
- **Which channels:** only those in `logs.channels` (default `['stack']`); the first is the default. A name must be
  letters, digits, `_`, `.` and `-`, at most 64 characters.

**Docker and Kubernetes.** Each container or pod has its own disk, and workers often run in other containers. The tools
read only the files on the server that answers the request: the log lines of a worker in another container are not
there. Supported setups: a shared log volume mounted in every container, or a database or Redis log channel (read
with other tools).

## How a call reads

- **From the end.** Each file is read from its end, newest entry first. A large file is never loaded into memory.
- **One read budget per call:** `logs.max_bytes` (default 200,000 bytes, at least 10,000). When the budget runs out,
  the result is `partial`, and the note says how far it read ("Read the last … bytes (…); older entries were not
  searched.").
- **Stacks.** In a stack, the files share one read budget and are opened in the stack's order; their entries are
  merged by time. When the budget runs out before a file is opened, that file is not read. The note and `files` name
  only the files that were read, so a file of the channel that is not named was not read, and entries of any time in
  it may be missing. Raise `logs.max_bytes`, or call the tool for that file's own channel. A file that two channels
  reach is read once.
- **Times.** Logs are read in the app timezone unless a stamp carries an offset. `from` and `to` without an offset are
  in the app timezone. Daily files are found by name; a day with no daily file is not an error.
- **Entries.** A message is the first line of an entry up to its context; a line break inside a message moves the rest
  into `context`. A context over 2,000 bytes is cut ("…[cut … bytes]").
- **Redaction.** Log lines are untrusted data. Known secret formats are redacted before the search and before the cut;
  other text is returned as written. `contains` matches the redacted text only.

## How `logs_recent_errors` groups errors

It reads the entries at `error`, `critical`, `alert` and `emergency` since `since` (default 24 hours before now), and
groups them by a fingerprint of the message.

The pattern of a message is the **redacted** message with these parts replaced, so a known secret never shows in it:

| Part | Becomes | Example |
|---|---|---|
| A UUID | `{uuid}` | `9d6e2f1a-3b4c-4d5e-8f90-a1b2c3d4e5f6` |
| A hex ID of 8 or more characters, with a letter and a digit | `{hex}` | `7f3a9c21d4` |
| An ID of 16 or more letters and digits, with a letter and a digit | `{id}` | `a8f3k29xq7m2p4z1` |
| A number (also with a decimal part) | `{n}` | `1234`, `30.5` |

The fingerprint is the first 12 hex characters of a SHA-1 of the level and the pattern, so the same message at
`error` and at `critical` is two groups. The pattern is cut to 500 characters before it is hashed, and shown cut to 300.

**Best effort.** The grouping is best effort: a hex ID that has only digits becomes `{n}` (about 2 % of 8-character
hex IDs fall into a second group), and quoted values such as an email address are not normalised.

**Counts are lower bounds** when the read budget runs out before `since`: the note says so and names the time before
which errors may be missing ("Read the last … bytes (…); errors older than … may be missing. Counts are lower
bounds."). When a stack file was not opened at all, the note names no time ("older errors may be missing"), and
errors of any time in the unread file may be missing.

## Every reason a channel or a file is not read

The notes are listed under [`logs_search`](tools.md#logs_search). Both tools use them.

## Known limits

- **A formatter changed through `tap`** is not detected: such a file is "has no entry in Laravel's line format or the
  JSON format", or "… in its last N bytes" for a file larger than the budget.
- **A JSON context whose keys hold a known secret** is shown as its redacted JSON (a string), not as an object:
  redaction keeps the keys of an object.
- **Log forging.** A log line that copies Laravel's header (`[2026-10-01 12:00:00] production.ERROR: …`) inside a
  message can make a second entry.
- **A JSON `formatter_with` that turns off `appendNewline`** writes no lines, so nothing can be read.
- **A file that changes while it is read** (rotated or truncated) stops that file: "File … changed while it was read;
  its older entries were not searched."
- **With a start time** (`from`, or `since`), a search stops inside the first file that holds an older entry; see
  [Progress](progress.md) for what this does to the progress reports.

## `doctor`

The **Logs** check covers both tools: a bad `logs.max_bytes` fails, no valid channel fails, an entry that is not a name
warns by its position, each part that cannot be read warns, and the package's audit channel in `logs.channels` warns
(an agent with `logs_search` would read every developer's tool calls and their params). See
[Doctor](doctor.md#what-it-checks).
