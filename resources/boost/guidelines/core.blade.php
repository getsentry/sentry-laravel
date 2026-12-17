@php
/** @var \Laravel\Boost\Install\GuidelineAssist $assist */
@endphp
# Sentry

This application reports errors, traces and logs to Sentry with `sentry/sentry-laravel`.

## Setup

- To set up Sentry or change what it collects, follow `vendor/sentry/sentry-laravel/SETUP_CHECKLIST.md`. It is Sentry's setup guide for coding agents.
- Settings live in `config/sentry.php`, which reads `.env`. The DSN goes in `.env` as `SENTRY_LARAVEL_DSN`. Do not commit it or write it in `config/sentry.php`.
- On Laravel 11 and later, unhandled exceptions reach Sentry only through `Integration::handles($exceptions)` in `withExceptions` in `bootstrap/app.php`. Keep that call.
- After you change the Sentry settings, run `{{ $assist->artisanCommand('config:clear') }}`, then `{{ $assist->artisanCommand('sentry:test') }}`, and check that it reports success.

## Errors

- Let unhandled exceptions reach Laravel's exception handler, which reports them to Sentry. Do not catch an exception only to log it.
- If you catch an exception and the code continues, report it with `report($exception)`. This uses the same handler, so the `dontReport` rules still apply.
- On Laravel 11 and later, add data to the errors and traces of a request or job with Laravel's `Context::add()`. The SDK sends that data with each event.

## Logs and tracing

- Write logs with `Log::` as usual. The `sentry_logs` channel in the log stack sends them to Sentry as logs. The `sentry` channel turns each log record into a Sentry issue, so add it only when the user asks for that.
- Requests, queue jobs, database queries, HTTP client calls and other framework work are traced automatically when `traces_sample_rate` is set. Wrap other slow work in `\Sentry\trace()` to see it as a span.
- To monitor a scheduled task, add `->sentryMonitor()` where the task is scheduled, or set `SENTRY_CRONS_MONITOR_SCHEDULED_TASKS=true` to monitor all of them.
