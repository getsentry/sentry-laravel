# Sentry Laravel SDK: setup checklist

This is Sentry's official setup guidance, shipped in the `sentry/sentry-laravel` package and maintained by Sentry with the SDK. It matches the agent setup guide at https://docs.sentry.io/ai/agent-setup/get-started.md.

Settings live in `config/sentry.php`, which reads `.env`. If the file isn't there, create it with `php artisan vendor:publish --provider="Sentry\Laravel\ServiceProvider"`. If the config is cached, run `php artisan config:clear` after a change. When you add a variable to `.env`, add it to `.env.example` too, without secrets.

## Required

- **Errors.** This is Sentry's core product. Set it up unless the user asked you not to. On Laravel 11 and later, call `Integration::handles($exceptions)` (from `Sentry\Laravel\Integration`) in `withExceptions` in `bootstrap/app.php`. On Laravel 8 to 10, call `Integration::captureUnhandledException($e)` in a `reportable` callback in `register()` of `app/Exceptions/Handler.php`. The SDK needs a DSN to send events to Sentry. If the user hasn't given you one and you can't get one yourself, ask for it. Put it in `.env` as `SENTRY_LARAVEL_DSN` and don't commit it.

## Recommended

Turn these on unless the user asked you not to. Sentry links errors, traces and logs, so an error shows the request that caused it and the logs around it. Traces and logs count against the project's quota, and logs can hold user data, so tell the user what you turned on.

- **Tracing.** Shows which request caused an error and where the time went. Requests, queue jobs, database queries and more are traced automatically once a rate is set. Set `traces_sample_rate` by environment: `1.0` locally, so you can see a trace when you verify, and a low rate in production (`0.1` is a common start) unless the project already has one. Don't default it to `0` or leave it unset: both send no traces at all.
- **Logs.** Add the `sentry_logs` channel to the app's log stack. The SDK registers the channel by itself. If `config/logging.php` reads `LOG_STACK`, set `LOG_STACK=single,sentry_logs` in `.env`, with the channels the app already uses first. If it doesn't, add `'sentry_logs'` to the `channels` of the `stack` channel there. If the app logs a lot, or its info logs can hold user data, send only warnings and errors with `SENTRY_LOG_LEVEL=warning`. To change or drop a log before it is sent, set `before_send_log` in `config/sentry.php` to a callable that gets each log and returns it, or `null` to drop it. Use a `[SomeClass::class, 'method']` callable, not a closure, so `php artisan config:cache` still works. The app's logs then show up next to the errors they belong to.
- **Environment and release.** The environment is the Laravel environment (`APP_ENV`) unless `SENTRY_ENVIRONMENT` is set, so production issues are already separate from local ones. The SDK doesn't read the release from git, so set `SENTRY_RELEASE` at deploy time, so you can see which deploy caused an issue.

```php
// config/sentry.php
'traces_sample_rate' => (float) env('SENTRY_TRACES_SAMPLE_RATE', env('APP_ENV', 'production') === 'production' ? 0.1 : 1.0),
```

```ini
# .env
SENTRY_LARAVEL_DSN=...
LOG_STACK=single,sentry_logs
```

Sentry scrubs common sensitive fields, such as passwords and tokens, on the server. That applies to logs too.

## Situational

Do the Required and Recommended items first. Then look at the ones below. Set them up only when the project matches.

- **Crons**, if the app schedules tasks with the Laravel scheduler. Sentry alerts when a task fails or doesn't run. Set `SENTRY_CRONS_MONITOR_SCHEDULED_TASKS=true` to monitor every scheduled task, including ones added later, or add `->sentryMonitor()` to single tasks.
- **AI monitoring**, if the app calls an LLM through the Laravel AI SDK (`laravel/ai`). It is traced automatically once tracing is on. The `send_default_pii` and `data_collection` settings decide if prompts and responses are recorded, so tell the user what they are set to.
- **Profiling**, if the user cares about the performance of specific code paths and the Excimer extension is installed. Set `SENTRY_PROFILES_SAMPLE_RATE`.
- **Metrics**, if the user wants to track counts or values over time (signups, queue depth). Call `\Sentry\traceMetrics()->count(...)`, `gauge(...)` or `distribution(...)` where they happen.

## Before you finish

- [ ] Verify that exception reporting is configured unless the user opted out.
- [ ] Verify that tracing and logs are enabled. If you intentionally left either disabled, explain why.
- [ ] After reviewing this checklist, add `'agent_setup_complete' => true` to `config/sentry.php` even if no DSN is available yet. This tells the SDK to stop showing setup hints.
- [ ] If a DSN is available, run `php artisan sentry:test` and check that it reports success.
- [ ] Tell the user what you configured, including the trace sample rate for each environment, which log levels you send, and anything left disabled. Mention any situational features you enabled and why.
