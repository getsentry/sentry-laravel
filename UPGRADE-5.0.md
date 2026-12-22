# Upgrade 4.x to 5.0

This guide lists the breaking changes in version 5.0 of the Sentry Laravel SDK.

Version 5.0 requires `sentry/sentry` 5.0. Code that uses the PHP SDK directly should also follow the
[PHP SDK upgrade guide](https://github.com/getsentry/sentry-php/blob/master/UPGRADE-5.0.md).

<details>
<summary>Upgrading with an AI coding agent? Use this prompt.</summary>

```text
Upgrade this project from version 4 to version 5 of the Sentry Laravel SDK (sentry/sentry-laravel).

1. Run `composer require "sentry/sentry-laravel:^5.0@RC" --with-all-dependencies`. If Composer's
   `post-autoload-dump` script (`php artisan package:discover`) fails because application boot code
   (for example in a service provider) still calls version 4 APIs, continue with the upgrade and
   re-run `php artisan package:discover` once the code is updated.
2. Read vendor/sentry/sentry-laravel/UPGRADE-5.0.md completely. It is the source of truth for every
   breaking change. If the project also uses the PHP SDK directly (the Sentry\ namespace or the
   \Sentry\...() helper functions), read vendor/sentry/sentry/UPGRADE-5.0.md as well. Version 5 is
   newer than what you know about these SDKs, so do not rely on your memory of their API. When the
   guides do not cover something, read the code in vendor/sentry/sentry-laravel/src and
   vendor/sentry/sentry/src instead of guessing.
3. Search the whole project for usages of the SDK: config/sentry.php, the SENTRY_* variables in the
   .env files, bootstrap/app.php and the exception handler, the `sentry` and `sentry_logs` log
   channels (and any custom Sentry Monolog handlers) in config/logging.php, the Sentry facade,
   app('sentry'), type-hints on Sentry\State\HubInterface, everything from the Sentry\ namespace,
   the \Sentry\...() helper functions, traces_sampler and before_send* callbacks, classes that
   extend SDK types such as SentryHandler, and scripts or CI workflows that invoke sentry:publish.
4. Apply the changes from the guides to every usage you found.
5. Run `php artisan package:discover` if it failed in step 1, then run the static analysis and the
   tests of the project, if it has them, and fix what the upgrade broke.

Some changes do not cause an error, so nothing will point you to them. Check each of these explicitly:

- Removed options and legacy flat breadcrumb keys (breadcrumbs.sql_queries, breadcrumbs.logs,
  breadcrumbs.octane_tick_info, breadcrumbs.octane_task_info) are ignored silently. Compare every
  option in config/sentry.php with the guide. If the project has no published config file, check
  the SENTRY_* environment variables instead.
- The send_default_pii option is gone, and the defaults of the data_collection option collect more
  data than before, whichever value send_default_pii had. What gets collected is a privacy decision
  that is mine to make: apply the restrictive configuration from the guide, which is the closest to
  the old behavior, and list what I could enable on top of it. This only applies if data_collection
  is missing from config/sentry.php or set to null, which is what a config file published with
  version 4 contains. If the project already configures data_collection, send_default_pii was
  already ignored and the existing data_collection configuration keeps applying, so only remove
  send_default_pii.
- The breadcrumbs.sql_bindings and tracing.sql_bindings options are gone. A config file that was
  published before no longer reads SENTRY_TRACE_SQL_BINDINGS_ENABLED until data_collection is added
  to it. If the project already configures data_collection, these options were already ignored, so
  only remove them.
- The max_request_body_size value none is no longer valid and falls back to medium, which collects
  request bodies. Replace it with never. Also note that Spotlight URLs with a path no longer have
  /stream appended, and max_value_length now defaults to null (no truncation) instead of 1024.
- HTTP transaction names are now prefixed with the HTTP method (for example `GET /up` and
  `GET /api/orders/{order}`). Update ignore_transactions entries in config/sentry.php (including
  the 4.x defaults `'/up'` and `'/^\/(horizon|telescope|_debugbar)(\/|$)/'`) so they match the
  method prefix, and update any traces_sampler callbacks that match on transaction name or read
  `url` from transaction context data (which is now `url.path`).
- The client is never null anymore. Remove the null checks, and tell me where one of them was used
  to detect that the SDK is not configured (check
  `$client instanceof \Sentry\NoOpClient || $client->getOptions()->getDsn() === null` instead,
  since Laravel still binds a `Sentry\Client` with a `null` DSN when no DSN is configured).
- Sentry\Metrics\Metrics and \Sentry\metrics() still exist, but they are a different API now
  (replacing TraceMetrics). Code that calls the old Metrics API still has to be migrated.
- Event processors no longer run for check-ins, logs and metrics. If one of them filters or scrubs
  that data, move the logic to before_send_check_in, before_send_log or before_send_metric.
- Sentry\Monolog\LogsHandler and Sentry\Monolog\LogToSentryIssueHandler skip records that contain a
  Throwable in context['exception']. When replacing the removed Sentry\Monolog\Handler, pair them
  with Sentry\Monolog\ExceptionToSentryIssueHandler so logged exceptions are not silently dropped.
- Do not pass SentrySdk::getIsolationScope() into long-lived factories or middleware such as
  GuzzleTracingMiddleware::trace(), as that pins a single scope across requests; omit the argument
  so the active isolation scope is resolved per request. Move boot-time scope data that should
  apply to every request or job in long-running workers (such as Octane or queue workers) to
  getGlobalScope().
- Check before_send callbacks that filter on exception mechanism type `generic` (SDK captures now
  use `auto.function.laravel.exception_handler`, `auto.log.laravel`, or
  `auto.db.laravel.model_violation`) and before_send_log callbacks that read the
  `sentry.trace.parent_span_id` attribute (use `Log::getSpanId()` instead).
- Check before_send_transaction callbacks that look for Laravel AI classification spans by the op
  `gen_ai.evaluate` or the operation name `evaluate` (now `gen_ai.decide` and `decide`).
- Jobs that run synchronously no longer get a scope of their own. Tell me where a job sets tags, the
  user or other scope data and can run with the sync driver or dispatchSync().
- The enable_logs and enable_metrics options are gone, so logs and metrics are sent whenever their
  APIs or the sentry_logs log channel are used. Tell me if the project relied on SENTRY_ENABLE_LOGS
  or SENTRY_ENABLE_METRICS to turn them off in some environments.

When you are done, give me a summary of what you changed and a separate list of what I have to
decide or check myself. Include the changes that affect what shows up in Sentry: transactions with
HTTP status codes 301, 305-399, or 401-404 are no longer sent by default, HTTP transactions and
route-named errors are prefixed with the HTTP method, HTTP server transactions use `url.path` and
other convention-compliant URL attributes instead of `url`, SDK-captured exceptions use specific
mechanism types instead of `generic`, Laravel AI classification spans use `gen_ai.decide` instead of
`gen_ai.evaluate`, error events can get a different transaction name, logs carry a `span_id` instead
of `sentry.trace.parent_span_id` and `sentry_logs` interpolates PSR-3 placeholders, duplicate
captures of the same Throwable within a runtime context are discarded by DedupeIntegration, and the
events of failed queue jobs and of sync jobs carry different scope data.
```

</details>

## Breaking Changes

### Hub replaced by `Sentry`

The PHP SDK removed the Hub (`Sentry\State\HubInterface`, `Sentry\State\Hub`, `SentrySdk::getCurrentHub()`).
Its state now lives in a global scope and an isolation scope.

- `Sentry\State\HubInterface` is no longer bound in the container. `app('sentry')` (or the custom alias of your
  service provider), the `Sentry` facade and the new `Sentry\Laravel\Sentry::class` binding all resolve the
  same `Sentry\Laravel\Sentry` instance.
- Replace type-hints on `HubInterface` with `Sentry`:

  ```php
  // Before (4.x)
  public function __construct(\Sentry\State\HubInterface $sentry) {}

  // After (5.0)
  public function __construct(\Sentry\Laravel\Sentry $sentry) {}
  ```

- `app('sentry')->captureException()`, `Sentry::captureException()`, `getLastEventId()`, `configureScope()`,
  `withScope()`, `pushScope()`/`popScope()`, `startTransaction()`, `getSpan()`/`setSpan()` and `getTransaction()`
  keep working through `Sentry`. The differences to the Hub are:
  - `getClient()` never returns `null`. When no client is bound it returns a `Sentry\NoOpClient`; when the Laravel
    service provider boots without a DSN configured it still binds a `Sentry\Client` whose DSN is `null`. To check
    whether Sentry is configured, replace `getClient() === null` with
    `$client instanceof \Sentry\NoOpClient || $client->getOptions()->getDsn() === null`.
  - `getLastEventId()` now only tracks error and message events (`EventType::event()`) and keeps the previous ID when
    an event is dropped, instead of being overwritten or cleared by transactions, check-ins, or dropped events.
  - `addBreadcrumb()` returns `void` instead of `bool`.
  - `pushScope()` returns the pushed `Sentry\State\IsolationScope`.
  - `setSpan()` returns the `Sentry` instance.
- `Sentry` adds `getGlobalScope()`, `getIsolationScope()`, `withIsolationScope()` and `configureIsolationScope()`.

### Scope callbacks receive an `IsolationScope`

`configureScope()`, `withScope()` and `Integration::configureScope()` pass a `Sentry\State\IsolationScope`.
`Sentry\State\Scope` is now an abstract base class without setters, so type-hint the callback parameter with
`IsolationScope`:

```php
// Before (4.x)
\Sentry\configureScope(function (\Sentry\State\Scope $scope): void {
    $scope->setTag('feature', 'checkout');
});

// After (5.0)
\Sentry\configureIsolationScope(function (\Sentry\State\IsolationScope $scope): void {
    $scope->setTag('feature', 'checkout');
});
```

The `\Sentry\configureScope()` function was renamed to `\Sentry\configureIsolationScope()` in the PHP SDK.
`configureScope()` on the `Sentry` facade, `app('sentry')` and `Integration::configureScope()` keeps working, and
`Sentry` also provides `configureIsolationScope()`.

The `\Sentry\withScope()` function was removed from the PHP SDK. Use `\Sentry\withIsolationScope()` instead. `withScope()`
on the `Sentry` facade and `app('sentry')` keeps working:

```php
// Before (4.x)
\Sentry\withScope(function (\Sentry\State\Scope $scope) use ($exception): void {
    $scope->setTag('feature', 'checkout');

    \Sentry\captureException($exception);
});

// After (5.0)
\Sentry\withIsolationScope(function (\Sentry\State\IsolationScope $scope) use ($exception): void {
    $scope->setTag('feature', 'checkout');

    \Sentry\captureException($exception);
});
```

### `SentryHandler`

- The constructor takes a `Sentry\Laravel\Sentry` instead of a `Sentry\State\HubInterface`.
- The protected `$hub` property was renamed to `$sentry`.

### `AboutCommandIntegration`

`Sentry\Laravel\Console\AboutCommandIntegration::__invoke()` takes a `Sentry` instead of a `HubInterface`.

### Queue job scopes

A job processed by a queue worker still gets a scope of its own, which is popped when the job finishes. When the job
throws, its scope stays active until the worker has reported the exception, so the event contains the breadcrumbs, tags
and trace of the job no matter how the exception is captured: through `Integration::handles()`, with
`app('sentry')->captureException()` or `\Sentry\captureException()` in your exception handler, or by the `sentry` log
channel. The scope is popped when the worker continues with the next iteration of its loop, stops, or when the
`queue:work` command finishes. Previously the scope of a job that threw stayed active until the next job started.

Jobs that run synchronously, with the `sync` queue driver or `dispatchSync()`, no longer get a scope of their own. They
run in the scope of the request, command or job that dispatched them, so their breadcrumbs and everything they set on
the scope stay on that scope and are part of the events captured there, including the exception of a job that threw.

### Removed deprecated methods and options

- `Sentry\Laravel\Integration::sentryW3CTracingMeta()` was removed. It already returned an empty string.
- `Sentry\Laravel\BaseServiceProvider::couldHavePerformanceTracingEnabled()` was removed.
- `Sentry\Laravel\Features\Feature::shouldSendDefaultPii()` was removed. Read the `data_collection` option instead, for
  example `SentrySdk::getClient()->getOptions()->getDataCollection()->shouldCollectUserInfo()`.
- Legacy flat breadcrumb configuration keys (`breadcrumbs.sql_queries`, `breadcrumbs.logs`,
  `breadcrumbs.octane_tick_info`, and `breadcrumbs.octane_task_info`) are no longer read. Use the nested `breadcrumbs`
  array in `config/sentry.php` instead:

  ```php
  // Before (4.x)
  'breadcrumbs.sql_queries' => false,
  'breadcrumbs.logs' => false,

  // After (5.0)
  'breadcrumbs' => [
      'sql_queries' => false,
      'logs' => false,
  ],
  ```

### `sentry:publish` command

The deprecated `--without-javascript-sdk` option of `php artisan sentry:publish` was removed. It had no effect since the
command stopped installing the JavaScript SDK. Remove the option from scripts that pass it, otherwise the command fails.

### `send_default_pii` replaced by `data_collection`

The `send_default_pii` option (`SENTRY_SEND_DEFAULT_PII`) and the legacy data collection it controlled were removed. The
`data_collection` option now always decides which data is collected automatically. An empty array or `null` applies the
default of every option, `null` no longer keeps the legacy options.

If your config already sets `data_collection` to an array, `send_default_pii`, `breadcrumbs.sql_bindings` and
`tracing.sql_bindings` were already ignored and your configuration keeps applying. You only have to remove these
options from your config. The rest of this section is for applications where `data_collection` is missing or `null`,
which is what a config file published with 4.x contains.

The defaults collect more data than `send_default_pii` did, with either value:

- The IP address of the request and the authenticated user (id, username and email) are set on the events.
- Cookies, HTTP headers, URL query parameters and function arguments in stack frames are collected, and values whose
  name matches the built-in list of sensitive terms are replaced with `[Filtered]`.
- HTTP headers, cookies and bodies of the request and its response are attached to the transaction, and those of the
  requests sent with the HTTP client to their spans, along with the full URL.
- The bindings of SQL queries are attached to their breadcrumbs and spans as `db.query.parameter.<key>`, and the
  parameters of Redis commands to their spans.
- The data of queued jobs that were pushed as an array payload is attached to the queue spans.
- The inputs and outputs of the `laravel/ai` integration are attached to the spans, including the tool definitions,
  which are now part of the inputs.

To restrict the collection to roughly what `send_default_pii => false` collected before, opt out of these categories in
`config/sentry.php`:

```php
'data_collection' => [
    'user_info' => false,
    'cookies' => ['mode' => 'off'],
    'http_bodies' => ['incomingRequest'],
    'gen_ai' => ['inputs' => false, 'outputs' => false],
    'database_query_data' => false,
    'queues' => false,
],
```

The following changed along with it:

- The `breadcrumbs.sql_bindings` (`SENTRY_BREADCRUMBS_SQL_BINDINGS_ENABLED`) and `tracing.sql_bindings` options were
  removed, together with the `bindings` breadcrumb data and the `db.sql.bindings` span data they added. Use
  `data_collection.database_query_data` instead, which is enabled by default and also covers the parameters of Redis
  commands. The default config file sets it from `SENTRY_TRACE_SQL_BINDINGS_ENABLED`, a config file that was
  published before has to be updated to keep using that environment variable:

  ```php
  'data_collection' => [
      'database_query_data' => env('SENTRY_TRACE_SQL_BINDINGS_ENABLED', true),
  ],
  ```
- The body of requests that are not forms is collected from the raw body, bodies that cannot be parsed are sent as
  `[Filtered]`, and the query string is collected as it was received.
- Uploaded files are no longer added to the request data, and the `max_request_body_size` value `always` collects
  bodies up to 100,000 bytes instead of bodies of any size.
- The `X-Forwarded-For` and `X-Real-IP` request headers are no longer filtered by default, and the `Cookie` and
  `Set-Cookie` headers are no longer part of the collected headers. To filter additional headers, add terms to the deny
  list, a header is filtered if its name contains one of the terms:

  ```php
  'data_collection' => [
      'http_headers' => [
          'request' => ['mode' => 'denyList', 'terms' => ['x-tenant-id']],
      ],
  ],
  ```
- HTTP client spans and breadcrumbs only contain `http.query` when the URL has a query string (with its values
  filtered) and `http.fragment` when the URL has a fragment.
- `sentry:publish` no longer asks whether to send default PII and no longer writes `SENTRY_SEND_DEFAULT_PII` to the
  `.env` file. The `--with-send-default-pii` option was removed.
- The `about` command no longer shows the `Send Default PII` and `Data Collection` rows.

### Options removed or changed in the PHP SDK

These options are passed from `config/sentry.php` to the PHP SDK, so update them in your config. Options that no
longer exist are ignored, a published config file that still contains them keeps working:

- `enable_tracing` was removed. Use `traces_sample_rate` or `traces_sampler`.
- `spotlight_url` was removed. Pass the URL to the `spotlight` option. A URL with a path is used as it is, `/stream`
  is only appended to a URL without a path such as `http://localhost:8969`.
- `enable_logs` (`SENTRY_ENABLE_LOGS`) and `enable_metrics` (`SENTRY_ENABLE_METRICS`) were removed. Logs and metrics are
  sent whenever their APIs or the `sentry_logs` log channel are used, and buffered logs are always flushed when the
  application terminates. To stop sending them, return `null` from the `before_send_log` or `before_send_metric`
  callback.
- `context_lines` was removed. Use `data_collection.frame_context_lines`.
- `max_value_length` now defaults to `null` instead of `1024`, so serialized string values are no longer truncated by
  default. `Options::getMaxValueLength()` returns `?int` and `Options::setMaxValueLength()` accepts `?int`. Set
  `max_value_length` to a positive integer (for example `1024`) to opt back into truncation.
- `strict_trace_propagation` was removed. Use `strict_trace_continuation`.
- `attach_metric_code_locations` and `before_send_metrics` were removed. Use `before_send_metric` to filter the metrics
  sent with `\Sentry\metrics()`.
- The `max_request_body_size` value `none` was renamed to `never`. A config that still passes `none` falls back to the
  default `medium`, so request bodies are collected until the value is changed.
- `trace_ignore_status_codes` now defaults to `[301, [305, 399], [401, 404]]`, so transactions for responses with status
  codes `301`, `305`–`399`, or `401`–`404` are no longer sent by default. This also covers matched routes that respond
  with those status codes, for example through `abort(403)`, `abort(404)`, a missing route model binding, or a permanent
  redirect. Set the option to `[]` to keep sending them.

### Changes to the data sent to Sentry

- HTTP request transactions and route-named error events now include the HTTP method before the route URI (for example
  `GET /api/orders/{order}` and `POST /api/orders/{order}` instead of `/api/orders/{order}`). Update `ignore_transactions`
  in a published `config/sentry.php` (including the 4.x defaults `'/up'` and `'/^\/(horizon|telescope|_debugbar)(\/|$)/'`
  as well as any custom entries), along with Sentry alerts or dashboards that match on transaction name, to account for
  the HTTP method prefix:

  ```php
  // Before (4.x)
  'ignore_transactions' => [
      '/up',
      '/^\/(horizon|telescope|_debugbar)(\/|$)/',
  ],

  // After (5.0)
  'ignore_transactions' => [
      '/^([A-Z]+ )?\/up$/',
      '/^([A-Z]+ )?\/(horizon|telescope|_debugbar)(\/|$)/',
  ],
  ```
- Error events that Laravel did not name after a matched route get the name of the active transaction as their
  `transaction`, for example the transaction of a queue job, and otherwise the path of the request URL. In 4.x these
  events usually had no `transaction`.
- HTTP server transactions set `url.path` instead of `url`, and also set `url.full`, `url.scheme`, `server.address`,
  `server.port`, `url.query` (when the request has a query string), and `http.route` (when a route matched). `url.full`
  and `url.query` are filtered with `data_collection.url_query_params`. `traces_sampler` callbacks that read `url` from
  the transaction context data have to read `url.path`.
- The span that was active when a log was recorded is sent as the `span_id` of the log instead of the
  `sentry.trace.parent_span_id` attribute. This applies to the `sentry_logs` log channel and `\Sentry\logger()`.
  `before_send_log` callbacks that read the attribute have to use `Log::getSpanId()`, and searches or alerts in Sentry
  that filter on the attribute have to be changed.
- The `sentry_logs` log channel now replaces PSR-3 placeholders (such as `{user}`) in log messages with the matching
  context values, attaching the original template as `sentry.message.template` and parameter values as
  `sentry.message.parameter.<name>`. Its `sentry.origin` attribute also changed from `auto.logger.monolog` to
  `auto.log.monolog`.
- `Sentry\Integration\DedupeIntegration` is now enabled by default in the PHP SDK. Capturing the same `\Throwable`
  instance more than once within the same runtime context discards subsequent captures instead of sending duplicate
  error events.
- Laravel AI classification spans now use the op `gen_ai.decide` instead of `gen_ai.evaluate`. Their
  `gen_ai.operation.name` is `decide`, and their description starts with `decide`. `before_send_transaction` callbacks,
  searches, alerts and dashboards that filter on the old values have to be changed. Include both values in Sentry while
  you still have data from 4.x. The `tracing.gen_ai_evaluate` option and `SENTRY_TRACE_GEN_AI_EVALUATE_ENABLED` keep
  their names.
- Exceptions captured by the SDK no longer use the `generic` exception mechanism type. They follow the
  [Trace Origin](https://develop.sentry.dev/sdk/telemetry/traces/trace-origin/) naming scheme instead:
  - `auto.function.laravel.exception_handler` for exceptions reported through `Integration::handles()` or
    `Integration::captureUnhandledException()`.
  - `auto.log.laravel` for exceptions logged to the `sentry` log channel.
  - `auto.db.laravel.model_violation` for Eloquent model violations reported by the violation reporters.

  Exceptions captured with `\Sentry\captureException()`, the `Sentry` facade or `app('sentry')` keep the `generic`
  type. `before_send` callbacks, searches and alerts that filter on `mechanism:generic` have to be changed.

### PHP SDK APIs that are often used in Laravel applications

The [PHP SDK upgrade guide](https://github.com/getsentry/sentry-php/blob/master/UPGRADE-5.0.md) has the complete list and
the details. These are the changes Laravel applications run into most often:

- `SentrySdk::getCurrentHub()` was removed. Use `app('sentry')`, the `Sentry` facade or the `\Sentry\...()` functions.
- `Scope::addGlobalEventProcessor()` was removed. Use `SentrySdk::getGlobalScope()->addEventProcessor()`. Event
  processors only run for error events and transactions, no longer for check-ins, logs and metrics. Use
  `before_send_check_in`, `before_send_log` and `before_send_metric` for those.
- `\Sentry\traceMetrics()` was removed. Use `\Sentry\metrics()`, which returns the class that was called
  `TraceMetrics` before. The old Metrics API it returned in 4.x was removed.
- `\Sentry\getW3CTraceparent()` was removed. Use `\Sentry\getTraceparent()`.
- The `segment` of the user was removed. A `segment` key passed to `setUser()` is stored as user metadata instead, use
  a tag or a context for it.
- `ClientBuilder::setLogger()` and `ClientBuilder::getLogger()` were removed. Pass the PSR-3 logger through the
  `logger` option instead.
- `Sentry\Monolog\Handler` was removed, and `Sentry\Monolog\BreadcrumbHandler`,
  `Sentry\Monolog\LogToSentryIssueHandler` and `Sentry\Monolog\ExceptionToSentryIssueHandler` no longer take a
  `HubInterface` as their first constructor argument. Update the log channels in `config/logging.php` that create these
  handlers themselves. Because `Sentry\Monolog\LogsHandler` and `Sentry\Monolog\LogToSentryIssueHandler` skip records
  with a `\Throwable` in `context['exception']`, pair them with `Sentry\Monolog\ExceptionToSentryIssueHandler` when
  replacing `Sentry\Monolog\Handler` so logged exceptions are not silently dropped.
