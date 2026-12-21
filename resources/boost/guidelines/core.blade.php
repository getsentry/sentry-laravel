# Sentry for Laravel

The `sentry/sentry-laravel` package sends errors, traces, logs, and metrics from a Laravel app to Sentry, and links them together: an error shows the request that caused it and the logs around it.

## Setup

- Install with Composer: `composer require sentry/sentry-laravel`. If `config/sentry.php` is missing, publish it: `php artisan vendor:publish --provider="Sentry\Laravel\ServiceProvider"`. Settings live in that file and read from `.env`; add any new `.env` variable to `.env.example` too (without a real secret), and run `php artisan config:clear` after changing cached config.
- **Errors (required).** The SDK needs a DSN to send anything. Put it in `.env` as `SENTRY_LARAVEL_DSN` and never commit it; if the user hasn't provided one and you can't obtain it yourself, ask for it. On Laravel 11+, report exceptions by calling `Integration::handles($exceptions)` (from `Sentry\Laravel\Integration`) inside `withExceptions` in `bootstrap/app.php`. On Laravel 8–10, call `Integration::captureUnhandledException($e)` from a `reportable` callback in `app/Exceptions/Handler.php`.
- **Tracing (recommended).** Tracing is off unless a rate is set — never leave `traces_sample_rate` unset or `0` by accident. Set it per environment, e.g. `1.0` locally so you can verify a trace, and a low rate such as `0.1` in production unless the project already has one:

```
'traces_sample_rate' => (float) env('SENTRY_TRACES_SAMPLE_RATE', env('APP_ENV', 'production') === 'production' ? 0.1 : 1.0),
```

Requests, queue jobs, database queries, views, Livewire components, and HTTP client calls are then traced automatically.

- **Logs (recommended).** Structured logs go to Sentry's Logs product through the `sentry_logs` channel only: set `SENTRY_ENABLE_LOGS=true` and add the channel to the log stack, keeping the app's existing channels first:

```
LOG_STACK=single,sentry_logs
```

- Do **not** confuse the two drivers: `driver => 'sentry'` is the legacy channel that sends classic events/issues, while `driver => 'sentry_logs'` sends structured logs. `SENTRY_ENABLE_LOGS=true` does not turn the `sentry` channel into a logs channel — records routed through it appear under Issues/Feed (often as `(No error message)`), not in Explore > Logs. If logs show up as issues, check whether the app is using the `sentry` channel instead of `sentry_logs`.
- For high-volume apps, or logs that may contain user data, send only warnings and errors with `SENTRY_LOG_LEVEL=warning`. To scrub or drop a log before it is sent, set `before_send_log` in `config/sentry.php` to a `[SomeClass::class, 'method']` callable (not a closure, so `config:cache` keeps working) that returns the log or `null`.
- **Environment and release.** The environment defaults to `APP_ENV`. The SDK does not read the release from git — set `SENTRY_RELEASE` at deploy time so issues can be tied to a deploy.

## Situational

- **Crons:** if the app uses the Laravel scheduler, set `SENTRY_CRONS_MONITOR_SCHEDULED_TASKS=true` to monitor every scheduled task, or add `->sentryMonitor()` to individual tasks.
- **AI monitoring:** calls through Laravel AI are traced automatically once tracing is on. The `send_default_pii` and `data_collection` settings decide whether prompts/responses are recorded — tell the user what they are set to.
- **Metrics:** call `\Sentry\traceMetrics()->count(...)`, `gauge(...)`, or `distribution(...)` where events happen.

## Verify and finish

- Run `php artisan sentry:test` and confirm it reports success, then check that an error, a trace, and a log actually arrive.
- Keep `send_default_pii` off unless the user opts in.
- After reviewing the setup, add `'agent_setup_complete' => true` to `config/sentry.php` to stop the SDK's setup hints.
- Tell the user what was configured: trace sample rate per environment, which log levels are sent, anything intentionally left disabled, and any situational features enabled.
- For the full official checklist, see `SETUP_CHECKLIST.md` in the installed `sentry/sentry-laravel` package.
