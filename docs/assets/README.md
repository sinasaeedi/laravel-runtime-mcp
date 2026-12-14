# Recording the README GIF

`failed-jobs.gif` in this folder is the short recording at the top of the README: an agent finds why invoice jobs
failed. It is recorded by a person, in a real terminal, with a real agent session. This page is the script, so a new
recording shows the same story.

The GIF is not in the Composer package: `.gitattributes` export-ignores `/docs/assets`. GitHub and Packagist show it
from the repository.

## The app

A fresh Laravel app on your own machine, with this package installed and the quick start of the README done
(PostgreSQL, the read-only role, `runtime-mcp:doctor` passes). Set these in its `.env`, so the server name is
`myapp-staging` and no real host appears:

```dotenv
APP_NAME=MyApp
APP_ENV=staging
APP_URL=http://staging.example.test:8000
QUEUE_CONNECTION=database
```

Add `127.0.0.1 staging.example.test` to your hosts file, and allow these tools for your key in
`AppServiceProvider::boot()`:

```php
foreach (['queue_failed_jobs_summary', 'queue_failed_jobs_list', 'queue_failed_job_show', 'logs_search'] as $tool) {
    Gate::define('runtime-mcp.'.$tool, fn (Principal|User $who) => $who instanceof Principal && $who->name === 'sina');
}
```

## The seeded data

A job that always fails the same way, in `app/Jobs/SendInvoice.php`:

```php
<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendInvoice implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $invoiceId) {}

    public function handle(): void
    {
        Log::error('PDF service timed out while rendering an invoice', ['invoice_id' => $this->invoiceId]);

        throw new RuntimeException("Invoice {$this->invoiceId}: the PDF service did not answer within 30 seconds.");
    }
}
```

A command in `routes/console.php` that queues twelve of them:

```php
Artisan::command('demo:failed-invoices', function () {
    foreach (range(1001, 1012) as $id) {
        App\Jobs\SendInvoice::dispatch($id);
    }
    $this->info('Queued 12 invoice jobs. Run: php artisan queue:work --stop-when-empty');
});
```

Then:

```bash
php artisan demo:failed-invoices
php artisan queue:work --stop-when-empty
php artisan serve --port=8000
```

The `failed_jobs` table now holds 12 failed `App\Jobs\SendInvoice` jobs, and `storage/logs/laravel.log` holds their
errors.

## The terminal

- 100 columns by 30 rows, a dark theme, a font size that reads well at 800 pixels wide.
- A new Claude Code session in an empty folder, with the server added by the command that
  `php artisan runtime-mcp:key sina` prints:
  `claude mcp add --transport http myapp-staging http://staging.example.test:8000/mcp --header "Authorization: Bearer rmcp_…"`.
  Put that key's `RUNTIME_MCP_API_KEYS` value in the app's `.env` first.
- Start Claude Code with only the server's tools, in manual mode:

  ```bash
  claude --tools "" --permission-mode manual \
    --append-system-prompt "Use only the myapp-staging tools. Keep each answer under 10 lines. Summarize a stack trace in one line."
  ```

  `--tools ""` turns off the built-in tools. Without it, an agent on the same machine reads the job's source file from
  the disk, and the recording shows an agent that goes around the server. Manual mode asks before each tool call, so
  the viewer sees the tool names: approve each one. The appended prompt keeps the answers short; it must not mention
  "rules", or the agent says that a rule hides the stack trace, which the package does not do.
- Put the app in a folder without your name in its path, for example `/var/www/myapp`: the stack trace shows it.

## The three prompts

Type each one, and wait for the answer before the next:

1. `Why did the invoice jobs fail on myapp-staging in the last day?`
   The agent calls `queue_failed_jobs_summary`: 12 failed `App\Jobs\SendInvoice` jobs, all `RuntimeException`.
2. `Show me one of them in full.`
   The agent calls `queue_failed_jobs_list`, then `queue_failed_job_show`: the exception and the stack trace, with
   the job's data as `[redacted:payload]`.
3. `Is there anything in the logs around that time?`
   The agent calls `logs_search`: the "PDF service timed out" errors, at the same times.

## The file

Trim the pauses, keep it under 30 seconds and under about 5 MB, and save it as `docs/assets/failed-jobs.gif`. Never
record a real key: blur or crop the `claude mcp add` line if it is on screen.

The current GIF was cut from an 80-second recording like this: the typing at 4 times its speed, the waits and approvals
at 6 times, each answer for 3 seconds at normal speed, the window frame cropped, then 800 pixels wide at 12 frames a
second (`ffmpeg` for the cuts, `gifski --quality 80` for the GIF): 24.5 seconds, 2.4 MB.
