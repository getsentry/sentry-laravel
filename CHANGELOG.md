# Changelog

## 5.0.0-RC1

The Sentry SDK team is happy to announce the first release candidate of Sentry Laravel SDK v5.0.0.

This is a pre-release of the next major version. The API is stabilizing ahead of the final 5.0.0 release, and we welcome feedback before the stable release. To try it out, install the release candidate explicitly (`sentry/sentry` 5.0 is already stable, and `--with-all-dependencies` allows Composer to upgrade the locked `sentry/sentry` 4.x dependency automatically):

```bash
composer require "sentry/sentry-laravel:^5.0@RC" --with-all-dependencies
```

Please refer to the [UPGRADE-5.0.md](UPGRADE-5.0.md) guide for a complete list of breaking changes and how to migrate from 4.x.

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
  to detect that the SDK is not configured (use `instanceof \Sentry\NoOpClient` instead).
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
mechanism types instead of `generic`, error events can get a different transaction name, logs carry
a `span_id` instead of `sentry.trace.parent_span_id` and `sentry_logs` interpolates PSR-3
placeholders, duplicate captures of the same Throwable within a runtime context are discarded by
DedupeIntegration, and the events of failed queue jobs and of sync jobs carry different scope data.
```

</details>

### Breaking Changes

The following breaking changes were introduced since `5.0.0-beta1`:

- Require the stable `sentry/sentry` `^5.0` release and adapt to the final PHP SDK 5.0 API. [(#1303)](https://github.com/getsentry/sentry-laravel/pull/1303), [(#1324)](https://github.com/getsentry/sentry-laravel/pull/1324)
  - `\Sentry\configureScope()` was renamed to `\Sentry\configureIsolationScope()` in the PHP SDK (`configureScope()` on the `Sentry` facade, `app('sentry')`, and `Integration::configureScope()` keeps working).
  - `ClientBuilder::setLogger()` and `ClientBuilder::getLogger()` were removed; configure the SDK logger via the `logger` option instead.
  - `trace_ignore_status_codes` now defaults to `[301, [305, 399], [401, 404]]` instead of `[404]`.
  - `max_value_length` was re-introduced and defaults to `null` (no truncation) instead of `1024`.
  - `Sentry\Integration\DedupeIntegration` is now enabled by default, discarding duplicate captures of the same `\Throwable` within a runtime context.
  - `getLastEventId()` now only tracks error and message events and keeps the previous ID when an event is dropped.
  - Breadcrumbs moved exclusively to `IsolationScope` (no longer available on `GlobalScope`).

- Prefix HTTP server transaction names and route-named error events with the request HTTP method (for example `GET /api/orders/{order}` instead of `/api/orders/{order}`). Update `ignore_transactions` entries in published `config/sentry.php` files (including the 4.x defaults `'/up'` and `'/^\/(horizon|telescope|_debugbar)(\/|$)/'`) as well as alerts or dashboards matching on transaction name. [(#1339)](https://github.com/getsentry/sentry-laravel/pull/1339)

  ```php
  // config/sentry.php
  'ignore_transactions' => [
      '/^([A-Z]+ )?\/up$/',
      '/^([A-Z]+ )?\/(horizon|telescope|_debugbar)(\/|$)/',
  ],
  ```

- Send convention-compliant URL attributes on HTTP server transactions: replace `url` with `url.path`, and also set `url.full`, `url.query`, `url.scheme`, `server.address`, `server.port`, and `http.route`. Update `traces_sampler` callbacks that read `url` from the transaction context data to read `url.path`. [(#1340)](https://github.com/getsentry/sentry-laravel/pull/1340)

- Use specific exception mechanism types following the Trace Origin scheme instead of `generic` for SDK-captured exceptions: `auto.function.laravel.exception_handler` for unhandled exceptions, `auto.log.laravel` for the `sentry` log channel, and `auto.db.laravel.model_violation` for Eloquent model violations. Update `before_send` callbacks, searches, and alerts filtering on `mechanism:generic`. [(#1337)](https://github.com/getsentry/sentry-laravel/pull/1337)

- Remove legacy flat breadcrumb configuration keys (`breadcrumbs.sql_queries`, `breadcrumbs.logs`, `breadcrumbs.octane_tick_info`, and `breadcrumbs.octane_task_info`). Use the nested `breadcrumbs` array in `config/sentry.php` instead. [(#1341)](https://github.com/getsentry/sentry-laravel/pull/1341)

- Remove the deprecated `--without-javascript-sdk` option from `php artisan sentry:publish`. [(#1327)](https://github.com/getsentry/sentry-laravel/pull/1327)

### Features

- Add `configureIsolationScope()` to the `Sentry` facade and `app('sentry')` to match the PHP SDK's `\Sentry\configureIsolationScope()` helper. [(#1326)](https://github.com/getsentry/sentry-laravel/pull/1326)
- Add a setup checklist (`SETUP_CHECKLIST.md`) and hint integration that points coding agents setting up Sentry to recommended features like tracing and logs. [(#1299)](https://github.com/getsentry/sentry-laravel/pull/1299)

### Bug Fixes

- Replace PSR-3 placeholders in `sentry_logs` log messages with context values, attach `sentry.message.template` and `sentry.message.parameter.<name>` attributes, and update `sentry.origin` from `auto.logger.monolog` to `auto.log.monolog`. [(#1334)](https://github.com/getsentry/sentry-laravel/pull/1334)
- Send `user.id` as a string on logs and metrics. [(#1336)](https://github.com/getsentry/sentry-laravel/pull/1336)
- Only record `http.fragment` on HTTP client spans and breadcrumbs when the URL has a fragment. [(#1338)](https://github.com/getsentry/sentry-laravel/pull/1338)
- Report SQL query span `server.port` as an integer. [(#1335)](https://github.com/getsentry/sentry-laravel/pull/1335)
- Report queue receive latency in milliseconds instead of seconds. [(#1333)](https://github.com/getsentry/sentry-laravel/pull/1333)
- Sanitize Artisan command input parameters and Redis command parameters using `data_collection`. [(#1331)](https://github.com/getsentry/sentry-laravel/pull/1331), [(#1330)](https://github.com/getsentry/sentry-laravel/pull/1330)
- Detect Spotlight from URL and string configuration values when booting the SDK. [(#1323)](https://github.com/getsentry/sentry-laravel/pull/1323)
- Finish `notification.send` spans when notification sending fails. [(#1279)](https://github.com/getsentry/sentry-laravel/pull/1279)
- Finish `view.render` spans and restore the parent span when view rendering throws. [(#1288)](https://github.com/getsentry/sentry-laravel/pull/1288)
- Finish Laravel AI tool, embeddings, and classification spans when they fail, and preserve completed model steps when a Laravel AI call fails. [(#1287)](https://github.com/getsentry/sentry-laravel/pull/1287), [(#1315)](https://github.com/getsentry/sentry-laravel/pull/1315), [(#1316)](https://github.com/getsentry/sentry-laravel/pull/1316)
- Use `Str::startsWith()` in `sentry:test` for PHP 7.2 compatibility. [(#1325)](https://github.com/getsentry/sentry-laravel/pull/1325)

## 5.0.0-beta1

The Sentry SDK team is happy to announce the first beta release of Sentry Laravel SDK v5.0.0.

This is a pre-release of the next major version. The API can still change before the stable release, so we do not recommend it for production yet. To try it out, install the beta explicitly. The PHP SDK has to be listed as well, because Composer does not install pre-releases of a dependency on its own:

```bash
composer require "sentry/sentry-laravel:^5.0@beta" "sentry/sentry:^5.0@beta"
```

### Breaking Changes

Please refer to the [UPGRADE-5.0.md](UPGRADE-5.0.md) guide for a complete list of breaking changes and how to migrate.

<details>
<summary>Upgrading with an AI coding agent? Use this prompt.</summary>

```text
Upgrade this project from version 4 to version 5 of the Sentry Laravel SDK (sentry/sentry-laravel).

1. Run `composer require "sentry/sentry-laravel:^5.0@beta" "sentry/sentry:^5.0@beta"`.
2. Read vendor/sentry/sentry-laravel/UPGRADE-5.0.md completely. It is the source of truth for every
   breaking change. If the project also uses the PHP SDK directly (the Sentry\ namespace or the
   \Sentry\...() helper functions), read vendor/sentry/sentry/UPGRADE-5.0.md as well. Version 5 is
   newer than what you know about these SDKs, so do not rely on your memory of their API. When the
   guides do not cover something, read the code in vendor/sentry/sentry-laravel/src and
   vendor/sentry/sentry/src instead of guessing.
3. Search the whole project for usages of the SDK: config/sentry.php, the SENTRY_* variables in the
   .env files, bootstrap/app.php and the exception handler, the `sentry` and `sentry_logs` log
   channels in config/logging.php, the Sentry facade, app('sentry'), type-hints on
   Sentry\State\HubInterface, everything from the Sentry\ namespace, and classes that extend SDK
   types such as the SentryHandler.
4. Apply the changes from the guides to every usage you found.
5. Run the static analysis and the tests of the project, if it has them, and fix what the upgrade
   broke.

Some changes do not cause an error, so nothing will point you to them. Check each of these explicitly:

- Removed options are ignored silently. Compare every option in config/sentry.php with the guide. If
  the project has no published config file, check the SENTRY_* environment variables instead.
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
  request bodies. Replace it with never.
- The client is never null anymore. Remove the null checks, and tell me where one of them was used
  to detect that the SDK is not configured.
- Jobs that run synchronously no longer get a scope of their own. Tell me where a job sets tags, the
  user or other scope data and can run with the sync driver or dispatchSync().
- The enable_logs option is gone, so the sentry_logs log channel sends logs whenever it is used.
  Tell me if the project relied on SENTRY_ENABLE_LOGS to turn it off in some environments.

When you are done, give me a summary of what you changed and a separate list of what I have to
decide or check myself. Include the changes that affect what shows up in Sentry: transactions with
a 404 status are no longer sent, error events can get a different transaction name, logs carry a
span_id instead of the sentry.trace.parent_span_id attribute, and the events of failed queue jobs
and of sync jobs carry different scope data.
```

</details>

- Require version 5 of the PHP SDK. Its Hub has been removed, so `Sentry\State\HubInterface` is no longer bound in the container. `app('sentry')`, the `Sentry` facade and type-hints now resolve the new `Sentry\Laravel\Sentry` class, which keeps the methods of the Hub. [(#1219)](https://github.com/getsentry/sentry-laravel/pull/1219)

  ```php
  // Before
  public function __construct(\Sentry\State\HubInterface $sentry) {}

  // After
  public function __construct(\Sentry\Laravel\Sentry $sentry) {}
  ```

- `getClient()` never returns `null`. When Sentry is not configured it returns a `Sentry\NoOpClient`. [(#1219)](https://github.com/getsentry/sentry-laravel/pull/1219)

- The callbacks of `configureScope()`, `withScope()` and `Integration::configureScope()` receive a `Sentry\State\IsolationScope` instead of a `Sentry\State\Scope`. The `\Sentry\withScope()` function has been removed from the PHP SDK, use `\Sentry\withIsolationScope()` or `withScope()` on the `Sentry` facade instead. [(#1219)](https://github.com/getsentry/sentry-laravel/pull/1219)

- The `SentryHandler` constructor takes a `Sentry\Laravel\Sentry` instead of a `HubInterface`, and its `$hub` property has been renamed to `$sentry`. [(#1219)](https://github.com/getsentry/sentry-laravel/pull/1219)

- The scope of a queue job that threw is popped once the worker has reported the exception, instead of when the next job starts. Jobs that run synchronously no longer get a scope of their own and run in the scope that dispatched them. [(#1219)](https://github.com/getsentry/sentry-laravel/pull/1219)

- The `send_default_pii` option has been removed. The `data_collection` option now always decides which data the SDK collects, and its defaults collect more data than `send_default_pii` did. [(#1241)](https://github.com/getsentry/sentry-laravel/pull/1241)

  If you already configure `data_collection`, it keeps applying as before and you only have to remove `send_default_pii` from your config. Otherwise, including when `data_collection` is `null`, restrict the collection to roughly what `send_default_pii => false` collected before with:

  ```php
  // config/sentry.php
  'data_collection' => [
      'user_info' => false,
      'cookies' => ['mode' => 'off'],
      'http_bodies' => ['incomingRequest'],
      'gen_ai' => ['inputs' => false, 'outputs' => false],
      'database_query_data' => false,
      'queues' => false,
  ],
  ```

- The `breadcrumbs.sql_bindings` and `tracing.sql_bindings` options have been removed. Use `data_collection.database_query_data` instead, which also covers the parameters of Redis commands. They were already ignored when `data_collection` was configured. [(#1241)](https://github.com/getsentry/sentry-laravel/pull/1241)

- `sentry:publish` no longer asks whether to send default PII, and its `--with-send-default-pii` option has been removed. [(#1241)](https://github.com/getsentry/sentry-laravel/pull/1241)

- The `trace_ignore_status_codes` option now defaults to `[404]`, so transactions of requests that end in a `404` response are no longer sent, including those of matched routes.

- The options that the PHP SDK removed are no longer available in `config/sentry.php`, such as `enable_tracing`, `spotlight_url`, `enable_logs`, `enable_metrics`, `context_lines`, `max_value_length` and `strict_trace_propagation`. Logs and metrics are always sent when their APIs or the `sentry_logs` log channel are used.

- The deprecated `Integration::sentryW3CTracingMeta()`, `BaseServiceProvider::couldHavePerformanceTracingEnabled()` and `Feature::shouldSendDefaultPii()` methods have been removed. [(#1219)](https://github.com/getsentry/sentry-laravel/pull/1219), [(#1241)](https://github.com/getsentry/sentry-laravel/pull/1241)

### Features

- Add `getGlobalScope()`, `getIsolationScope()` and `withIsolationScope()` to the `Sentry` facade and `app('sentry')`. Data on the global scope is applied to every event of the process and survives across requests and jobs in long-running workers, while the isolation scope holds the data of the current request, command or job. [(#1219)](https://github.com/getsentry/sentry-laravel/pull/1219)

  ```php
  use Sentry\Laravel\Facade as Sentry;

  // Applied to every event of this worker process
  Sentry::getGlobalScope()->setTag('worker', 'queue-1');

  // Applied to the events of the current request, command or job
  Sentry::getIsolationScope()->setTag('feature', 'checkout');
  ```

### Bug Fixes

- Stop registering the `QueryExecuted` listener when the `breadcrumbs.sql_queries` and `tracing.sql_queries` options are both disabled. [(#1240)](https://github.com/getsentry/sentry-laravel/pull/1240)
- Register the view name composer once per view factory instead of every time a view engine is resolved, which added a new composer for each request under Laravel Octane. [(#1236)](https://github.com/getsentry/sentry-laravel/pull/1236)
- Avoid the `SplObjectStorage` deprecation warnings on PHP 8.5 when scheduled tasks are monitored. [(#1242)](https://github.com/getsentry/sentry-laravel/pull/1242)

## 4.31.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.31.0.

### Bug Fixes

- Avoid PHP 8.5 deprecation warnings for `SplObjectStorage::attach()` and `SplObjectStorage::contains()` when monitoring scheduled tasks. [(#1242)](https://github.com/getsentry/sentry-laravel/pull/1242)
- Don't listen for `QueryExecuted` events when `breadcrumbs.sql_queries` or `tracing.sql_queries` is disabled, so database drivers that only do extra work when the event has a listener, such as `mongodb/laravel-mongodb`, no longer pay for it. [(#1240)](https://github.com/getsentry/sentry-laravel/pull/1240)
- Register the view composer that tracks view names for `view.render` spans only once per view factory, so composers no longer pile up and run on every render when view engines are resolved again, for example on Laravel Octane. [(#1236)](https://github.com/getsentry/sentry-laravel/pull/1236)

### Misc

- Bump the PHP SDK to version `4.38.0`

## 4.30.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.30.0.

### Features

- Add the `crons.monitor_scheduled_tasks` config option to monitor every scheduled task without adding `->sentryMonitor()` to each one. [(#1202)](https://github.com/getsentry/sentry-laravel/pull/1202)

  The schedule of each task is sent along with its check-ins, so Sentry creates the monitors and keeps them in sync. Use `crons.exclude_scheduled_tasks` to skip tasks by command, job class, task name or monitor slug, with `*` as a wildcard.

  ```php
  // config/sentry.php
  'crons' => [
      'monitor_scheduled_tasks' => env('SENTRY_CRONS_MONITOR_SCHEDULED_TASKS', false),
      'exclude_scheduled_tasks' => ['horizon:snapshot', 'scheduled_reports-*'],
  ],
  ```

  Tasks with `->sentryMonitor()` keep their own settings. Closures without a `name()`, sub-minute tasks, tasks that can skip runs (`when`, `skip`, `between`), tasks without a named timezone in a non-UTC app and tasks whose schedule Sentry would read differently are not monitored automatically.

- Ignore Laravel Horizon, Laravel Telescope and Laravel Debugbar transactions by default. [(#1223)](https://github.com/getsentry/sentry-laravel/pull/1223)

  This only applies if you have not published the config file. To ignore them with a published config, add the pattern to `ignore_transactions`:

  ```php
  // config/sentry.php
  'ignore_transactions' => [
      '/up',
      '/^\/(horizon|telescope|_debugbar)(\/|$)/',
  ],
  ```

- Shorten the description of `view.render` spans for views rendered from a file, such as Laravel Folio pages, by removing the application base path. [(#1228)](https://github.com/getsentry/sentry-laravel/pull/1228)

### Bug Fixes

- Prefer the transaction name set by Laravel for the matched route over the request path when applying the transaction name to events. [(#1222)](https://github.com/getsentry/sentry-laravel/pull/1222)
- Fix dropped transactions caused by an `app.bootstrap` span with a negative duration, which could happen on Laravel Octane or when a route used `Artisan::call`. [(#1221)](https://github.com/getsentry/sentry-laravel/pull/1221)
- Remove the check-in IDs of launched background tasks from the scheduler context, so they no longer accumulate and grow the payload of jobs dispatched by later scheduled commands. [(#1220)](https://github.com/getsentry/sentry-laravel/pull/1220)
- Omit the `cache.ttl` and `session.ttl` span attributes when an entry never expires instead of sending `null`. [(#1205)](https://github.com/getsentry/sentry-laravel/pull/1205)

## 4.29.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.29.0.

### Features

- Add the `data_collection` config option to control which data is collected automatically. [(#1179)](https://github.com/getsentry/sentry-laravel/pull/1179)

  When `data_collection` is `null` (the default), data collection keeps following `send_default_pii`.

  ```php
  // config/sentry.php
  'data_collection' => [
      'user_info' => false,
      'http_bodies' => ['incomingRequest', 'outgoingRequest'],
      'database_query_data' => false,
      'gen_ai' => [
          'inputs' => false,
          'outputs' => true,
      ],
  ],
  ```

  When `data_collection` is set, the `breadcrumbs.sql_bindings` and `tracing.sql_bindings` options are ignored.

- Show the data collection status in `php artisan about`. [(#1198)](https://github.com/getsentry/sentry-laravel/pull/1198)
- Add the origin of slow HTTP client requests to their spans. Configure this with the `tracing.http_client_requests_origin` and `tracing.http_client_requests_origin_threshold_ms` options (default: `250`). [(#1066)](https://github.com/getsentry/sentry-laravel/pull/1066)
- Add `gen_ai.evaluate` spans for `laravel/ai` 1.0 classifications. Configure this with the `tracing.gen_ai_evaluate` option. [(#1181)](https://github.com/getsentry/sentry-laravel/pull/1181), [(#1182)](https://github.com/getsentry/sentry-laravel/pull/1182), [(#1199)](https://github.com/getsentry/sentry-laravel/pull/1199)
- Add `Integration::setConversationId()` to set the gen AI conversation ID for integrations that do not provide it, such as classifications, or for AI calls proxied across multiple requests. [(#1193)](https://github.com/getsentry/sentry-laravel/pull/1193)

### Bug Fixes

- Report cache operations from the session driver as `session.*` spans and breadcrumbs instead of `cache.*`. [(#1129)](https://github.com/getsentry/sentry-laravel/pull/1129)
- Finish the agent and chat spans of failed `laravel/ai` agent invocations so later requests do not inherit them. [(#1160)](https://github.com/getsentry/sentry-laravel/pull/1160)

### Misc

- Bump the PHP SDK to version `4.34.0`

## 4.28.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.28.0.

### Bug Fixes

- Normalize class-based Laravel Pennant feature flag names so Relay accepts them. [(#1159)](https://github.com/getsentry/sentry-laravel/pull/1159)
- Support token usage properties in `laravel/ai` 1.0 when tracing agents and embeddings. [(#1165)](https://github.com/getsentry/sentry-laravel/pull/1165)

### Misc

- Bump the PHP SDK to version `4.31.0` [(#1155)](https://github.com/getsentry/sentry-laravel/pull/1155)

## 4.27.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.27.0.

### Features

- Add support for tracing Laravel AI agent interactions, chats, tool executions, and embeddings when `laravel/ai` is installed. [(#1147)](https://github.com/getsentry/sentry-laravel/pull/1147)
- Add the `enable_metrics` config option and `SENTRY_ENABLE_METRICS` environment variable to toggle metrics. [(#1148)](https://github.com/getsentry/sentry-laravel/pull/1148)

## 4.26.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.26.0.

### Features

- Add support for overriding the monitor schedule used by `sentryMonitor`. [(#1136)](https://github.com/getsentry/sentry-laravel/pull/1136)

### Bug Fixes

- Update `sql_bindings` default values. [(#1135)](https://github.com/getsentry/sentry-laravel/pull/1135)
- Preserve the first Livewire component as the transaction root when multiple Livewire components are handled in the same transaction. [(#1138)](https://github.com/getsentry/sentry-laravel/pull/1138)

### Misc

- Exclude additional development-only files from Composer distribution archives. [(#1139)](https://github.com/getsentry/sentry-laravel/pull/1139), [(#1140)](https://github.com/getsentry/sentry-laravel/pull/1140)
- Bump the PHP SDK to version `4.28.0` [(#1144)](https://github.com/getsentry/sentry-laravel/pull/1144)

## 4.25.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.25.1.

### Bug Fixes

- Fix a recursive loop when detecting the session key for cache instrumentation. [(#1128)](https://github.com/getsentry/sentry-laravel/pull/1128)

## 4.25.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.25.0.

### Features

- Add support for the PHP SDK's `OTLPIntegration`. [(#1122)](https://github.com/getsentry/sentry-laravel/pull/1122)
- Add `SentryTracesSampleRate` job middleware to control trace sampling for individual jobs. [(#1114)](https://github.com/getsentry/sentry-laravel/pull/1114)

### Bug Fixes

- Preserve scope tags and context configured in `withExceptions(..)` callbacks for unhandled console exceptions. [(#1125)](https://github.com/getsentry/sentry-laravel/pull/1125)

## 4.24.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.24.0.

### Features

- Add `log_flush_threshold` to automatically flush buffered logs after a configured number of log records. [(#1116)](https://github.com/getsentry/sentry-laravel/pull/1116)

### Misc

- Bump the PHP SDK to version `4.23.0` [(#1116)](https://github.com/getsentry/sentry-laravel/pull/1116)

## 4.23.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.23.0.

### Features

- Add `strict_trace_continuation` support to only continue incoming traces when the upstream baggage `org_id` matches the SDK org ID. [(#1106)](https://github.com/getsentry/sentry-laravel/pull/1106)

### Bug Fixes

- Cast authenticated user email attributes to strings when populating the Sentry user scope [(#1101)](https://github.com/getsentry/sentry-laravel/pull/1101)

### Misc

- Bump the PHP SDK to version `4.22.0` [(#1106)](https://github.com/getsentry/sentry-laravel/pull/1106)

## 4.22.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.22.0.

### Features

- Add support for Laravel 13 [(#1102)](https://github.com/getsentry/sentry-laravel/pull/1102)

### Bug Fixes

- Reset the transaction name between Octane requests [(#1103)](https://github.com/getsentry/sentry-laravel/pull/1103)

## 4.21.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.21.1.

### Bug Fixes

- Fix view engine decorator decorating itself [(#1098)](https://github.com/getsentry/sentry-laravel/pull/1098)

## 4.21.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.21.0.

### Features

- Use Laravel Context to pass check-in IDs between processes [(#1084)](https://github.com/getsentry/sentry-laravel/pull/1084)

### Bug Fixes

- Explicitly escape `sentry-trace` and `baggage` headers [(#1091)](https://github.com/getsentry/sentry-laravel/pull/1091)
- Add `preg_quote` for environment variables [(#1093)](https://github.com/getsentry/sentry-laravel/pull/1093)

### Misc

- Bump the PHP SDK to version `4.21.0` [(#1095)](https://github.com/getsentry/sentry-laravel/pull/1095)

## 4.20.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.20.1.

### Misc

- Allow newer versions of `symfony/psr-http-message-bridge` dependency [(#1076)](https://github.com/getsentry/sentry-laravel/pull/1076)

## 4.20.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.20.0.

### Features

- Add support for Sentry metrics. [(#1072)](https://github.com/getsentry/sentry-laravel/pull/1072)
```php
// Counter metric
\Sentry\trace_metrics()->count('test-counter', 10, ['my-attribute' => 'foo']);

// Gauge metric
\Sentry\trace_metrics()->gauge('test-gauge', 50.0, ['my-attribute' => 'foo'], \Sentry\Unit::millisecond());

// Distribution metric
\Sentry\trace_metrics()->distribution('test-distribution', 20.0, ['my-attribute' => 'foo'], \Sentry\Unit::kilobyte());
```

### Misc

- Simplify usage of E_ALL [(#1067)](https://github.com/getsentry/sentry-laravel/pull/1067)

## 4.19.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.19.0.

### Features

- Add Laravel Pennant feature flags [(#1061)](https://github.com/getsentry/sentry-laravel/pull/1061)

  The SDK will now automatically capture feature flags resolved using [Laravel Pennant](https://laravel.com/docs/12.x/pennant) and attach them to events and spans.

### Bug Fixes

- Do not try to detect the session key on the CLI [(#1058)](https://github.com/getsentry/sentry-laravel/pull/1058)

## 4.18.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.18.0.

### Bug Fixes

- Ensure we flush logs when the application unexpectedly terminates [(#1052)](https://github.com/getsentry/sentry-laravel/pull/1052)

### Misc

- Use `SENTRY_LOG_LEVEL` environment variable instead of `SENTRY_LOGS_LEVEL` to be more consistent (`SENTRY_LOGS_LEVEL` will keep working as an alias for backward compatibility). [(#1051)](https://github.com/getsentry/sentry-laravel/pull/1051)
- Bump the PHP SDK to version `4.16.0` [(#1053)](https://github.com/getsentry/sentry-laravel/pull/1053)

## 4.17.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.17.0.

### Features

- Auto configure Sentry log channels. [(#1042)](https://github.com/getsentry/sentry-laravel/pull/1042)

Configuring the channel is no longer required. To enable logs for Sentry, the following environment variables
need to be configured:
```bash
LOG_CHANNEL=stack
LOG_STACK=single,sentry_logs
SENTRY_ENABLE_LOGS=true
```

Sentry will use `LOG_LEVEL` to determine the minimum log level, but it's possible to overwrite it just for Sentry
using `SENTRY_LOG_LEVEL`.

```bash
LOG_LEVEL=info
SENTRY_LOG_LEVEL=warning
```

### Misc

- Add `sentry.origin` attribute to `LogsHandler`. [(#1041)](https://github.com/getsentry/sentry-laravel/pull/1041) 

## 4.16.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.16.0.

### Features

- Allow logging exceptions [(#1035)](https://github.com/getsentry/sentry-laravel/pull/1035)

## 4.15.3

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.15.3.

### Bug Fixes

- Guard against empty cache event keys [(#1031)](https://github.com/getsentry/sentry-laravel/pull/1031)

## 4.15.2

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.15.2.

### Bug Fixes

- Replace the session key in cache span names by a placeholder [(#1009)](https://github.com/getsentry/sentry-laravel/pull/1009)

### Misc

- Bump the PHP SDK to version `4.15.2` [(#1028)](https://github.com/getsentry/sentry-laravel/pull/1028)

## 4.15.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.15.1.

### Misc

- Bump the PHP SDK to version `4.14.1` [(#1013)](https://github.com/getsentry/sentry-laravel/pull/1013)

## 4.15.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.15.0.

### Features

- Add support for Sentry Structured Logs [(#1000)](https://github.com/getsentry/sentry-laravel/pull/1000)

  To enable this feature, add the `sentry_logs` log channel in your `config/logging.php` configuration:

  ```php
  'channels' => [
      ...
      'sentry_logs' => [
          'driver' => 'sentry_logs',
          'level' => env('LOG_LEVEL', 'info'),
      ],
      ...
  ],
  ```

  Add `SENTRY_ENABLE_LOGS=true` to your `.env` file.

  Use the Log facade to sent your logs to Sentry. To learn more, head over to the [Laravel docs](https://laravel.com/docs/logging).

  ```php
  use Illuminate\Support\Facades\Log;

  Log::channel('sentry_logs')->info('User {id} failed to login.', ['id' => $user->id]);
  ```

  To learn more, head over to our [docs](https://docs.sentry.io/platforms/php/guides/laravel/logs/).

## 4.14.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.14.1.

### Bug Fixes

- Ensure there is a newline before writing env variables [(#1002)](https://github.com/getsentry/sentry-laravel/pull/1002)

  Fixed an issue where the `php artisan sentry:publish` command might not properly add newlines when writing environment variables to the `.env` file.

## 4.14.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.14.0.

### Bug Fixes

- Fix tracing when using Laravel Octane [(#997)](https://github.com/getsentry/sentry-laravel/pull/997)

  When using Laravel Octane, the SDK now correctly cleans up it's state after each request, ensuring that traces are correctly reported.

### Misc

- Add `sentry` prefix to publish group name [(#992)](https://github.com/getsentry/sentry-laravel/pull/992)

  When running `php artisan vendor:publish`, the Sentry package exports are now prefixed with `sentry`, making it easier to distinguish from other packages.

- Remove support for `traceparent` header [(#994)](https://github.com/getsentry/sentry-laravel/pull/994)

  The W3C's `traceparent` header is no longer automatically picked up and emitted by the SDK to prevent non-Sentry SDKs from starting a trace that is unwanted.

## 4.13.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.13.0.

### Features

- Add support for Laravel 12.0 [(#980)](https://github.com/getsentry/sentry-laravel/pull/980)

## 4.12.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.12.0.

### Features

- Improve generation of slug for scheduled job cron monitoring [(#977)](https://github.com/getsentry/sentry-laravel/pull/977)

  For scheduled jobs it's no longer needed to manually provide a slug to the [`->sentryMonitor()`](https://docs.sentry.io/platforms/php/guides/laravel/crons/#job-monitoring) call, it will be derived from the job class name.

### Bug Fixes

- Fix unable to parse notifiable [(#974)](https://github.com/getsentry/sentry-laravel/pull/974)
- Fix triggering a missing attribute violation [(#978)](https://github.com/getsentry/sentry-laravel/pull/978)

### Misc

- Disable scheduled task tracing for backgrounded tasks [(#975)](https://github.com/getsentry/sentry-laravel/pull/975)

  Backgrounded tasks show up a ~1ms transactions right now because we are effectively monitoring the time it takes to start the background process instead of the execution.
  We are [working on a solution](https://github.com/getsentry/sentry-laravel/pull/976) to this problem, but in the meantime, we are disabling the monitoring of backgrounded tasks (that was introduces in 4.11.0).

## 4.11.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.11.0.

### Features

- Add Scheduled Task Tracing [(#968)](https://github.com/getsentry/sentry-laravel/pull/968)

### Bug Fixes

- Fix retry count for queued jobs [(#967)](https://github.com/getsentry/sentry-laravel/pull/967)

## 4.10.2

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.10.2.

### Bug Fixes

- Fixed a PHP 8.4 deprecation notice when running `php artisan sentry:test` [(#963)](https://github.com/getsentry/sentry-laravel/pull/963)

## 4.10.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.10.1.

### Bug Fixes

- Fixed a PHP 8.4 deprecation notice [(#954)](https://github.com/getsentry/sentry-laravel/pull/954)

## 4.10.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.10.0.

### Features

- The SDK was updated to support PHP 8.4 [(#952)](https://github.com/getsentry/sentry-laravel/pull/952)

### Misc

- The SDK does no longer emit Metrics. All public Metrics APIs are now no-op, internal APIs were removed [(#951)](https://github.com/getsentry/sentry-laravel/pull/951)

## 4.9.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.9.0.

### Misc

- Allow the cache store used by the console scheduling integration to be overridden [(#942)](https://github.com/getsentry/sentry-laravel/pull/942)

- Set `http` breadcrumb levels based on response code [(#940)](https://github.com/getsentry/sentry-laravel/pull/940)

## 4.8.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.8.0.

### Bug Fixes

- Fix `php artisan sentry:publish` mangling the .env file [(#928)](https://github.com/getsentry/sentry-laravel/pull/928)

- Fix not (correctly) reporting transactions when using Laravel Octane [(#936)](https://github.com/getsentry/sentry-laravel/pull/936)

### Misc

- Improve the stacktrace of the `php artisan sentry:test` event [(#926)](https://github.com/getsentry/sentry-laravel/pull/926)

- Remove outdated JS SDK installation step from `php artisan sentry:publish` [(#930)](https://github.com/getsentry/sentry-laravel/pull/930)

## 4.7.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.7.1.

### Bug Fixes

- Always remove the `XSRF-TOKEN` cookie value before sending to Sentry [(#920)](https://github.com/getsentry/sentry-laravel/pull/920)
- Fix trace durations when using Octane [(#921)](https://github.com/getsentry/sentry-laravel/pull/921)
- Handle clousre route names [(#921)](https://github.com/getsentry/sentry-laravel/pull/921)
- Don't rely on facades when accessing the Laravel context [(#922)](https://github.com/getsentry/sentry-laravel/pull/922)
- Normalize array of cache key names before converting to string [(#923)](https://github.com/getsentry/sentry-laravel/pull/923)

## 4.7.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.7.0.

### Features

- Add support for Cache Insights Module [(#914)](https://github.com/getsentry/sentry-laravel/pull/914). To learn more about this module, visit https://docs.sentry.io/product/insights/caches/. This feature requires Laravel v11.11.0 or higher.

  Cache tracing is enabled by default for new SDK installations. To enable this feature in your existing installation, update your `config/sentry.php` file with `'cache' => env('SENTRY_TRACE_CACHE_ENABLED', true),` under `'tracing'`.

## 4.6.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.6.1.

### Bug Fixes

- Fix wrong queue grouping in the queue Insights Module [(#910)](https://github.com/getsentry/sentry-laravel/pull/910)

## 4.6.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.6.0.

### Features

- Add support for the Queue Insights Module [(#902)](https://github.com/getsentry/sentry-laravel/pull/902). To learn more about this module, visit https://docs.sentry.io/product/performance/queue-monitoring/.

  Queue tracing is enabled by default for new SDK installations. To enable this feature in your existing installation, update your `config/sentry.php` file with `'queue_jobs' => env('SENTRY_TRACE_QUEUE_JOBS_ENABLED', true),` or set `SENTRY_TRACE_QUEUE_JOBS_ENABLED=true` in your environment [(#903)](https://github.com/getsentry/sentry-laravel/pull/903)

### Bug Fixes

- Check if a span is sampled before creating child spans [(#898)](https://github.com/getsentry/sentry-laravel/pull/898)

- Always register the console `sentryMonitor()` macro. This fixes the macro not being available when using Laravel Lumen [(#900)](https://github.com/getsentry/sentry-laravel/pull/900)

- Avoid manipulating the config when resolving disks [(#901)](https://github.com/getsentry/sentry-laravel/pull/901)

### Misc

- Various Spotlight improvements, such as the addition of a new `SENTRY_SPOTLIGHT` environment variable and not requiring a DSN to be set to use Spotlight [(#892)](https://github.com/getsentry/sentry-laravel/pull/892)

## 4.5.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.5.1.

### Bug Fixes

- Fix discarded attribute violation reporter not accepting multiple property names [(#890)](https://github.com/getsentry/sentry-laravel/pull/890)

## 4.5.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.5.0.

### Features

- Limit when SQL query origins are being captured [(#881)](https://github.com/getsentry/sentry-laravel/pull/881)

  We now only capture the origin of a SQL query when the query is slower than 100ms, configurable by the `SENTRY_TRACE_SQL_ORIGIN_THRESHOLD_MS` environment variable.

- Add tracing and breadcrumbs for [Notifications](https://laravel.com/docs/11.x/notifications) [(#852)](https://github.com/getsentry/sentry-laravel/pull/852)

- Add reporter for `Model::preventAccessingMissingAttributes()` [(#824)](https://github.com/getsentry/sentry-laravel/pull/824)

- Make it easier to enable the debug logger [(#880)](https://github.com/getsentry/sentry-laravel/pull/880)

  You can now enable the debug logger by adding the following to your `config/sentry.php` file:

  ```php
  'logger' => Sentry\Logger\DebugFileLogger::class, // This will log SDK logs to `storage_path('logs/sentry.log')`
  ```
  
  Only use this in development and testing environments, as it can generate a lot of logs.

### Bug Fixes

- Fix Lighthouse operation not detected when query contained a fragment before the operation [(#883)](https://github.com/getsentry/sentry-laravel/pull/883)

- Fix an exception being thrown when the username extracted from the authenticated user model is not a string [(#887)](https://github.com/getsentry/sentry-laravel/pull/887)

## 4.4.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.4.1.

### Bug Fixes

- Fix `assertExists`/`assertMissing` can throw on the `FilesystemDecorator` [(#877)](https://github.com/getsentry/sentry-laravel/pull/877)

## 4.4.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.4.0.

### Features

- Add support for Laravel 11 Context [(#869)](https://github.com/getsentry/sentry-laravel/pull/869)

  If you are using Laravel 11 and the new "Context" capabilities we now automatically capture that context for you and it will be visible in Sentry.
  Read more about the feature in the [Laravel documentation](https://laravel.com/docs/11.x/context) and how to use it.


## 4.3.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.3.1.

### Bug Fixes

- Add missing methods to `FilesystemDecorator` [(#865)](https://github.com/getsentry/sentry-laravel/pull/865)

## 4.3.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.3.0.

### Features

- Add support for Laravel 11.0 [(#845)](https://github.com/getsentry/sentry-laravel/pull/845)

  If you're upgrading an existing Laravel 10 application to the new Laravel 11 directory structure, you must change how Sentry integrates into the exception handler. Update your `bootstrap/app.php` with:

  ```php
  <?php

  use Illuminate\Foundation\Application;
  use Illuminate\Foundation\Configuration\Exceptions;
  use Illuminate\Foundation\Configuration\Middleware;
  use Sentry\Laravel\Integration;
  
  return Application::configure(basePath: dirname(__DIR__))
      ->withRouting(
          web: __DIR__.'/../routes/web.php',
          commands: __DIR__.'/../routes/console.php',
          health: '/up',
      )
      ->withMiddleware(function (Middleware $middleware) {
          //
      })
      ->withExceptions(function (Exceptions $exceptions) {
          Integration::handles($exceptions);
      })->create();
    ```

  If you plan to perform up-time checks against the new Laravel 11 `/up` health URL, ignore this transaction in your `config/sentry.php` file, as not doing so could consume a substantial amount of your performance unit quota.

  ```php
  // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#ignore-transactions
  'ignore_transactions' => [
      // Ignore Laravel's default health URL
      '/up',
  ],
  ```

### Bug Fixes

- Set `queue.publish` spans as the parent of `queue.process` spans [(#850)](https://github.com/getsentry/sentry-laravel/pull/850)

- Consider all `http_*` SDK options from the Laravel client in the test command [(#859)](https://github.com/getsentry/sentry-laravel/pull/859)

## 4.2.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.2.0.

### Features

- Add new spans, measuring the time taken to queue a job [(#833)](https://github.com/getsentry/sentry-laravel/pull/833)

- Add support for `failure_issue_threshold` & `recovery_threshold` for `sentryMonitor()` method on scheduled commands [(#838)](https://github.com/getsentry/sentry-laravel/pull/838)

- Automatically flush metrics when the application terminates [(#841)](https://github.com/getsentry/sentry-laravel/pull/841)

- Add support for the W3C traceparent header [(#834)](https://github.com/getsentry/sentry-laravel/pull/834)

- Improve `php artisan sentry:test` to show internal log messages by default [(#842)](https://github.com/getsentry/sentry-laravel/pull/842)

## 4.1.2

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.1.2.

### Bug Fixes

- Fix unable to set `callable` for `integrations` option [(#826)](https://github.com/getsentry/sentry-laravel/pull/826)

- Fix performance traces not being collected for Laravel Lumen unless missing routes are reported [(#822)](https://github.com/getsentry/sentry-laravel/pull/822)

- Fix configuration options for queue job tracing not applying correctly [(#820)](https://github.com/getsentry/sentry-laravel/pull/820)

### Misc

- Allow newer versions of `symfony/psr-http-message-bridge` dependency [(#829)](https://github.com/getsentry/sentry-laravel/pull/829)

## 4.1.1

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.1.1.

### Bug Fixes

- Fix missing `sentryMonitor()` macro when command is called outside the CLI environment [(#812)](https://github.com/getsentry/sentry-laravel/pull/812)

- Don't call `terminating()` in Lumen apps below 9.1.4 [(#815)](https://github.com/getsentry/sentry-laravel/pull/815)

## 4.1.0

The Sentry SDK team is happy to announce the immediate availability of Sentry Laravel SDK v4.1.0.

### Features

- Capture SQL query bindings (parameters) in SQL query spans [(#804)](https://github.com/getsentry/sentry-laravel/pull/804)

  To enable this feature, update your `config/sentry.php` file or set the `SENTRY_TRACE_SQL_BINDINGS_ENABLED` environment variable to `true`.

  ```php
  'tracing' => [
      'sql_bindings' => true,
  ],
  ```

### Misc

- Unify backtrace origin span attributes [(#803)](https://github.com/getsentry/sentry-laravel/pull/803)
- Add `ignore_exceptions` & `ignore_transactions` to default config [(#802)](https://github.com/getsentry/sentry-laravel/pull/802)

## 4.0.0

The Sentry SDK team is thrilled to announce the immediate availability of Sentry Laravel SDK v4.0.0.

### Breaking Change

This version adds support for the underlying [Sentry PHP SDK v4.0](https://github.com/getsentry/sentry-php).
Please refer to the PHP SDK [sentry-php/UPGRADE-4.0.md](https://github.com/getsentry/sentry-php/blob/master/UPGRADE-4.0.md) guide for a complete list of breaking changes.

- This version exclusively uses the [envelope endpoint](https://develop.sentry.dev/sdk/envelopes/) to send event data to Sentry.

  If you are using [sentry.io](https://sentry.io), no action is needed.
  If you are using an on-premise/self-hosted installation of Sentry, the minimum requirement is now version `>= v20.6.0`.

- You need to have `ext-curl` installed to use the SDK.

- The `IgnoreErrorsIntegration` integration was removed. Use the `ignore_exceptions` option instead.

  ```php
  // config/sentry.php

  'ignore_exceptions' => [BadThingsHappenedException::class],
  ```

  This option performs an [`is_a`](https://www.php.net/manual/en/function.is-a.php) check now, so you can also ignore more generic exceptions.

### Features

- Enable distributed tracing for outgoing HTTP client requests [(#797)](https://github.com/getsentry/sentry-laravel/pull/797)

  This feature is only available on Laravel >= 10.14.
  When making a request using the Laravel `Http` facade, we automatically attach the `sentry-trace` and `baggage` headers.

  This behaviour can be controlled by setting `trace_propagation_targets` in your `config/sentry.php` file.

  ```php
  // config/sentry.php

  // All requests will contain the tracing headers. This is the default behaviour.
  'trace_propagation_targets' => null,

  // To turn this feature off completely, set the option to an empty array.
  'trace_propagation_targets' => [],

  // To only attach these headers to some requests, you can allow-list certain hosts.
  'trace_propagation_targets' => [
      'examlpe.com',
      'api.examlpe.com',
  ],
  ```

  Please make sure to remove any custom code that injected these headers previously.
  If you are using the `Sentry\Tracing\GuzzleTracingMiddleware` provided by our underlying PHP SDK, you must also remove it.

- Add support for Laravel Livewire 3 [(#798)](https://github.com/getsentry/sentry-laravel/pull/798)

  The SDK now creates traces and breadcrumbs for Livewire 3 as well.
  Both the class-based and Volt usage are supported.

  ```php
  // config/sentry.php

  'breadcrumbs' => [
      // Capture Livewire components in breadcrumbs
      'livewire' => true,
  ],
  'tracing' => [
      // Capture Livewire components as spans
      'livewire' => true,
  ],
  ```

- Add new fluent APIs [(#1601)](https://github.com/getsentry/sentry-php/pull/1601)

  ```php
  // Before
  $spanContext = new SpanContext();
  $spanContext->setDescription('myFunction');
  $spanContext->setOp('function');

  // After
  $spanContext = (new SpanContext())
      ->setDescription('myFunction');
      ->setOp('function');
  ```

- Simplify the breadcrumb API [(#1603)](https://github.com/getsentry/sentry-php/pull/1603)

  ```php
  // Before
  \Sentry\addBreadcrumb(
      new \Sentry\Breadcrumb(
          \Sentry\Breadcrumb::LEVEL_INFO,
          \Sentry\Breadcrumb::TYPE_DEFAULT,
          'auth',                // category
          'User authenticated',  // message (optional)
          ['user_id' => $userId] // data (optional)
      )
  );

  // After
  \Sentry\addBreadcrumb(
      category: 'auth',
      message: 'User authenticated', // optional
      metadata: ['user_id' => $userId], // optional
      level: Breadcrumb::LEVEL_INFO, // set by default
      type: Breadcrumb::TYPE_DEFAULT, // set by default
  );
  ```

- New default cURL HTTP client [(#1589)](https://github.com/getsentry/sentry-php/pull/1589)

### Misc

- The abandoned package `php-http/message-factory` was removed.
