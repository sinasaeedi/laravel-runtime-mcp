# Replay app logic on real data

Sometimes reading is not enough: you want to run your own code against real data, for example to see what a
recalculation would give for last week's orders, or to step through a job that failed. This package will never ship a
tool for that, and this page says how to do it safely instead.

## Why there is no Tinker tool

A Tinker, eval, shell or "run any PHP" tool runs the agent's code inside the app with all of the app's rights. That
code can open its own database connection with the full-rights credentials, read `.env`, write files and call any
API, so no other layer of this package can hold. A prompt injection in one customer email would become code that runs
on your server.

The one real need such a tool would serve is a replay of app logic on real data. It is met without any risk to the
server: **restore a recent production backup on a local machine, and use Laravel Boost there.**

## Step by step

1. **Take a recent backup** of the production database with your usual tool (`pg_dump`, `mysqldump`, your host's
   snapshot). Treat it as production data: it holds the same PII and secrets.
2. **Restore it on your own machine**, into a local database server that nothing else can reach. Keep the file
   encrypted at rest, and delete it when you are done. Follow your team's rules for production data on a laptop.
3. **Point a local checkout of the app at it**, in a local `.env`: `APP_ENV=local`, the local database, and every
   outside service turned off, so replayed code cannot reach real customers or systems:

   ```dotenv
   APP_ENV=local
   DB_HOST=127.0.0.1
   DB_DATABASE=myapp_replay
   MAIL_MAILER=log
   QUEUE_CONNECTION=sync
   BROADCAST_CONNECTION=log
   ```

   Also turn off or fake every payment, SMS, webhook and partner API your app calls. Never copy the production `.env`.
4. **Install Laravel Boost** for local development (`composer require laravel/boost --dev`; see the
   [Boost docs](https://laravel.com/docs/13.x/boost)), and connect your agent to it. Boost knows your code and runs on
   your machine.
5. **Replay the logic** with Tinker or a test on the restored data, with the agent's help.
6. **Delete the restored database and the backup file** when you are done.

Boost knows your code. Runtime MCP knows your running app. Use Runtime MCP to find out what happened on the server,
and a restored backup with Boost to find out what your code would do.
