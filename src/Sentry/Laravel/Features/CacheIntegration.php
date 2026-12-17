<?php

namespace Sentry\Laravel\Features;

use Illuminate\Cache\Events;
use Illuminate\Foundation\Application;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Session\Session;
use Illuminate\Redis\Events as RedisEvents;
use Illuminate\Redis\RedisManager;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Str;
use Sentry\Breadcrumb;
use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\DataCollection\KeyValueDataFilter;
use Sentry\Laravel\Features\Concerns\ResolvesEventOrigin;
use Sentry\Laravel\Features\Concerns\TracksPushedScopesAndSpans;
use Sentry\Laravel\Features\Concerns\WorksWithSpans;
use Sentry\Laravel\Integration;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;

class CacheIntegration extends Feature
{
    use WorksWithSpans, TracksPushedScopesAndSpans, ResolvesEventOrigin;

    /**
     * Indicates whether the cache integration is currently trying to detect the session key.
     *
     * @var bool
     */
    private $isDetectingSessionKey = false;

    /**
     * Indicates whether to attempt to detect the session key when running in the console.
     *
     * @internal this is mainly intended for testing purposes.
     *
     * @var bool
     */
    public static $detectSessionKeyOnConsole = false;

    public function isApplicable(): bool
    {
        return $this->isTracingFeatureEnabled('redis_commands', false)
            || $this->isTracingFeatureEnabled('cache')
            || $this->isBreadcrumbFeatureEnabled('cache');
    }

    public function onBoot(Dispatcher $events): void
    {
        if ($this->isBreadcrumbFeatureEnabled('cache')) {
            $events->listen([
                Events\CacheHit::class,
                Events\CacheMissed::class,
                Events\KeyWritten::class,
                Events\KeyForgotten::class,
            ], [$this, 'handleCacheEventsForBreadcrumbs']);
        }

        if ($this->isTracingFeatureEnabled('cache')) {
            $events->listen([
                Events\RetrievingKey::class,
                Events\RetrievingManyKeys::class,
                Events\CacheHit::class,
                Events\CacheMissed::class,

                Events\WritingKey::class,
                Events\WritingManyKeys::class,
                Events\KeyWritten::class,
                Events\KeyWriteFailed::class,

                Events\ForgettingKey::class,
                Events\KeyForgotten::class,
                Events\KeyForgetFailed::class,
            ], [$this, 'handleCacheEventsForTracing']);
        }

        if ($this->isTracingFeatureEnabled('redis_commands', false)) {
            $events->listen(RedisEvents\CommandExecuted::class, [$this, 'handleRedisCommands']);

            $this->container()->afterResolving(RedisManager::class, static function (RedisManager $redis): void {
                $redis->enableEvents();
            });
        }
    }

    public function handleCacheEventsForBreadcrumbs(Events\CacheEvent $event): void
    {
        switch (true) {
            case $event instanceof Events\KeyWritten:
                $message = 'Written';
                break;
            case $event instanceof Events\KeyForgotten:
                $message = 'Forgotten';
                break;
            case $event instanceof Events\CacheMissed:
                $message = 'Missed';
                break;
            case $event instanceof Events\CacheHit:
                $message = 'Read';
                break;
            default:
                // In case events are added in the future we do nothing when an unknown event is encountered
                return;
        }

        $displayKey = $this->replaceSessionKey($event->key);
        $category = $this->isCacheEventForActiveSession($event->key) ? 'session' : 'cache';

        Integration::addBreadcrumb(new Breadcrumb(
            Breadcrumb::LEVEL_INFO,
            Breadcrumb::TYPE_DEFAULT,
            $category,
            "{$message}: {$displayKey}",
            $event->tags ? ['tags' => $event->tags] : []
        ));
    }

    public function handleCacheEventsForTracing(Events\CacheEvent $event): void
    {
        if ($this->maybeHandleCacheEventAsEndOfSpan($event)) {
            return;
        }

        $this->withParentSpanIfSampled(function (Span $parentSpan) use ($event) {
            if ($event instanceof Events\RetrievingKey || $event instanceof Events\RetrievingManyKeys) {
                $keys = $this->normalizeKeyOrKeys(
                    $event instanceof Events\RetrievingKey
                        ? [$event->key]
                        : $event->keys
                );

                $isSessionOperation = count($keys) === 1 && $this->isCacheEventForActiveSession($keys[0]);
                $displayKeys = $isSessionOperation ? ['{sessionKey}'] : $this->replaceSessionKeys($keys);

                $this->pushSpan(
                    $parentSpan->startChild(
                        SpanContext::make()
                            ->setOp($isSessionOperation ? 'session.get' : 'cache.get')
                            ->setData([
                                $isSessionOperation ? 'session.key' : 'cache.key' => $displayKeys,
                            ])
                            ->setOrigin($isSessionOperation ? 'auto.session' : 'auto.cache')
                            ->setDescription(implode(', ', $displayKeys))
                    )
                );
            }

            if ($event instanceof Events\WritingKey || $event instanceof Events\WritingManyKeys) {
                $keys = $this->normalizeKeyOrKeys(
                    $event instanceof Events\WritingKey
                        ? [$event->key]
                        : $event->keys
                );

                $isSessionOperation = count($keys) === 1 && $this->isCacheEventForActiveSession($keys[0]);
                $displayKeys = $isSessionOperation ? ['{sessionKey}'] : $this->replaceSessionKeys($keys);

                $data = [
                    $isSessionOperation ? 'session.key' : 'cache.key' => $displayKeys,
                ];

                // A `null` TTL means the entry never expires, in which case the TTL is omitted
                if ($event->seconds !== null) {
                    $data[$isSessionOperation ? 'session.ttl' : 'cache.ttl'] = $event->seconds;
                }

                $this->pushSpan(
                    $parentSpan->startChild(
                        SpanContext::make()
                            ->setOp($isSessionOperation ? 'session.put' : 'cache.put')
                            ->setData($data)
                            ->setOrigin($isSessionOperation ? 'auto.session' : 'auto.cache')
                            ->setDescription(implode(', ', $displayKeys))
                    )
                );
            }

            if ($event instanceof Events\ForgettingKey) {
                $isSessionOperation = $this->isCacheEventForActiveSession($event->key);
                $displayKey = $isSessionOperation ? '{sessionKey}' : $this->replaceSessionKey($event->key);

                $this->pushSpan(
                    $parentSpan->startChild(
                        SpanContext::make()
                            ->setOp($isSessionOperation ? 'session.remove' : 'cache.remove')
                            ->setData([
                                $isSessionOperation ? 'session.key' : 'cache.key' => [$displayKey],
                            ])
                            ->setOrigin($isSessionOperation ? 'auto.session' : 'auto.cache')
                            ->setDescription($displayKey)
                    )
                );
            }
        });
    }

    public function handleRedisCommands(RedisEvents\CommandExecuted $event): void
    {
        $parentSpan = SentrySdk::getIsolationScope()->getSpan();

        // If there is no sampled span there is no need to handle the event
        if ($parentSpan === null || !$parentSpan->getSampled()) {
            return;
        }

        $context = SpanContext::make()
            ->setOp('db.redis')
            ->setOrigin('auto.cache.redis');

        $command = strtoupper($event->command);

        $context->setDescription($this->formatRedisCommandDescription($command, $event->parameters));
        $context->setStartTimestamp(microtime(true) - $event->time / 1000);
        $context->setEndTimestamp($context->getStartTimestamp() + $event->time / 1000);

        $data = [
            'db.redis.connection' => $event->connectionName,
        ];

        $options = SentrySdk::getClient()->getOptions();

        if ($options->getDataCollection()->shouldCollectDatabaseQueryData()) {
            $data['db.redis.parameters'] = $this->sanitizeRedisParameters($command, $event->parameters, $options);
        }

        if ($this->isTracingFeatureEnabled('redis_origin')) {
            $commandOrigin = $this->resolveEventOrigin();

            if ($commandOrigin !== null) {
                $data = array_merge($data, $commandOrigin);
            }
        }

        $context->setData($data);

        $parentSpan->startChild($context);
    }

    /**
     * @param array<int|string, mixed> $parameters
     */
    private function formatRedisCommandDescription(string $command, array $parameters): string
    {
        if ($command === 'AUTH' || !isset($parameters[0]) || !is_string($parameters[0])) {
            return $command;
        }

        // If the first parameter looks like a key we include it in the description
        if (!$this->looksLikeRedisKey($parameters[0])) {
            return $command;
        }

        return $command . ' ' . $this->replaceSessionKey($parameters[0]);
    }

    private function looksLikeRedisKey(string $value): bool
    {
        return $value !== '' && !Str::contains($value, "\n");
    }

    /**
     * @param array<int|string, mixed> $parameters
     *
     * @return array<int|string, mixed>
     */
    private function sanitizeRedisParameters(string $command, array $parameters, Options $options): array
    {
        if ($command === 'AUTH') {
            return array_fill(0, count($parameters), KeyValueDataFilter::FILTERED_VALUE);
        }

        $filter = new KeyValueDataFilter(KeyValueCollectionBehavior::denyList());

        // Filter associative key-value structures, non-scalars, cycles, and deep nesting using the SDK filter first
        $sanitized = $filter->filterKeyValueData($parameters) ?? $parameters;

        // Apply Laravel-specific string sanitization (session IDs and Redis-backed queue payloads)
        $sanitized = $this->sanitizeRedisStrings($sanitized, $options, $this->getSessionKey());

        if (in_array($command, ['EVAL', 'EVALSHA', 'EVAL_RO', 'EVALSHA_RO'], true)) {
            return $this->filterEvalArguments($sanitized, $filter);
        }

        if ($command === 'MSET' || $command === 'MSETNX') {
            return $this->filterPositionalKeyValuePairs($sanitized, 0, $filter);
        }

        if (in_array($command, ['HSET', 'HSETNX', 'HMSET'], true)) {
            $sanitized = $this->filterPositionalKeyValuePairs($sanitized, 1, $filter);
        }

        // For commands targeting a Redis key, filter non-numeric argument values against that key
        if (isset($sanitized[0]) && is_string($sanitized[0])) {
            $sanitized = $this->filterValuesForRedisKey($sanitized, $sanitized[0], $filter);
        }

        return $sanitized;
    }

    /**
     * Filter positional (key/field, value) pairs starting at $offset, e.g. HSET key field value or MSET k1 v1 k2 v2.
     *
     * @param array<int|string, mixed> $parameters
     *
     * @return array<int|string, mixed>
     */
    private function filterPositionalKeyValuePairs(array $parameters, int $offset, KeyValueDataFilter $filter): array
    {
        for ($i = $offset; array_key_exists($i, $parameters) && array_key_exists($i + 1, $parameters); $i += 2) {
            if (!is_string($parameters[$i])) {
                continue;
            }

            $filtered = $filter->filterKeyValueData([$parameters[$i] => $parameters[$i + 1]]);

            if ($filtered !== null) {
                $parameters[$i + 1] = $filtered[$parameters[$i]];
            }
        }

        return $parameters;
    }

    /**
     * Filter non-numeric ARGV values of EVAL/EVALSHA commands against their KEYS.
     * Supports both phpredis (`[$script, [...keys, ...args], $numKeys]`) and Predis (`[$script, $numKeys, ...keys, ...args]`).
     *
     * @param array<int|string, mixed> $parameters
     *
     * @return array<int|string, mixed>
     */
    private function filterEvalArguments(array $parameters, KeyValueDataFilter $filter): array
    {
        // phpredis format: [$script, [...keys, ...args], $numKeys]
        if (isset($parameters[1], $parameters[2]) && is_array($parameters[1]) && is_numeric($parameters[2])) {
            $numKeys = (int) $parameters[2];

            if ($numKeys > 0) {
                $redisKeys = implode(' ', array_filter(array_slice($parameters[1], 0, $numKeys), 'is_string'));
                $parameters[1] = $this->filterValuesForRedisKey($parameters[1], $redisKeys, $filter, $numKeys);
            }

            return $parameters;
        }

        // Predis format: [$script, $numKeys, ...keys, ...args]
        if (isset($parameters[1]) && is_numeric($parameters[1])) {
            $numKeys = (int) $parameters[1];

            if ($numKeys > 0) {
                $redisKeys = implode(' ', array_filter(array_slice($parameters, 2, $numKeys), 'is_string'));

                return $this->filterValuesForRedisKey($parameters, $redisKeys, $filter, 2 + $numKeys);
            }
        }

        return $parameters;
    }

    /**
     * @param array<int|string, mixed> $parameters
     *
     * @return array<int|string, mixed>
     */
    private function filterValuesForRedisKey(array $parameters, string $redisKey, KeyValueDataFilter $filter, int $startIndex = 1): array
    {
        foreach ($parameters as $index => $value) {
            if (!is_int($index) || $index < $startIndex || is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
                continue;
            }

            $filtered = $filter->filterKeyValueData([$redisKey => $value]);

            if ($filtered !== null) {
                $parameters[$index] = $filtered[$redisKey];
            }
        }

        return $parameters;
    }

    /**
     * @param array<int|string, mixed> $values
     *
     * @return array<int|string, mixed>
     */
    private function sanitizeRedisStrings(array $values, Options $options, ?string $sessionKey): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->sanitizeRedisStrings($value, $options, $sessionKey);
                continue;
            }

            if (!is_string($value)) {
                continue;
            }

            if ($sessionKey !== null && $value === $sessionKey) {
                $values[$key] = '{sessionKey}';
                continue;
            }

            $sanitizedPayload = $this->sanitizeRedisQueuePayload($value, $options);

            if ($sanitizedPayload !== null) {
                $values[$key] = $sanitizedPayload;
            }
        }

        return $values;
    }

    private function sanitizeRedisQueuePayload(string $value, Options $options): ?string
    {
        $decodedPayload = $this->decodeQueueJobPayload($value);

        if ($decodedPayload === null) {
            return null;
        }

        $filteredData = QueueIntegration::filterPayloadData($decodedPayload, $options);

        if ($filteredData === null) {
            return KeyValueDataFilter::FILTERED_VALUE;
        }

        $decodedPayload['data'] = $filteredData;

        return json_encode($decodedPayload) ?: KeyValueDataFilter::FILTERED_VALUE;
    }

    /**
     * Decode a JSON string if it looks like a Laravel queue job payload.
     *
     * @return array<string, mixed>|null
     */
    private function decodeQueueJobPayload(string $value): ?array
    {
        if ($value === '' || $value[0] !== '{' || strpos($value, '"data"') === false) {
            return null;
        }

        $decoded = json_decode($value, true);

        if (!is_array($decoded) || !array_key_exists('data', $decoded)) {
            return null;
        }

        if (!isset($decoded['job']) && !isset($decoded['displayName']) && !isset($decoded['uuid'])) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function maybeHandleCacheEventAsEndOfSpan(Events\CacheEvent $event): bool
    {
        // End of span for RetrievingKey and RetrievingManyKeys events
        if ($event instanceof Events\CacheHit || $event instanceof Events\CacheMissed) {
            $finishedSpan = $this->maybeFinishSpan(SpanStatus::ok());

            if ($finishedSpan !== null && $finishedSpan->getOp() === 'session.get' && count($finishedSpan->getData('session.key', [])) === 1) {
                $finishedSpan->setData([
                    'session.hit' => $event instanceof Events\CacheHit
                ]);
            } elseif ($finishedSpan !== null && count($finishedSpan->getData()['cache.key'] ?? []) === 1) {
                $finishedSpan->setData([
                    'cache.hit' => $event instanceof Events\CacheHit
                ]);
            }

            return true;
        }

        // End of span for WritingKey and WritingManyKeys events
        if ($event instanceof Events\KeyWritten || $event instanceof Events\KeyWriteFailed) {
            $finishedSpan = $this->maybeFinishSpan(
                $event instanceof Events\KeyWritten ? SpanStatus::ok() : SpanStatus::internalError()
            );

            if ($finishedSpan !== null) {
                if ($finishedSpan->getOp() === 'session.put') {
                    $finishedSpan->setData([
                        'session.success' => $event instanceof Events\KeyWritten
                    ]);
                } else {
                    $finishedSpan->setData([
                        'cache.success' => $event instanceof Events\KeyWritten
                    ]);
                }
            }

            return true;
        }

        // End of span for ForgettingKey event
        if ($event instanceof Events\KeyForgotten || $event instanceof Events\KeyForgetFailed) {
            $this->maybeFinishSpan();

            return true;
        }

        return false;
    }

    /**
     * Indicates whether the given cache event key belongs to the active cache-backed session.
     *
     * @param mixed $key
     */
    private function isCacheEventForActiveSession($key): bool
    {
        if (!is_string($key)) {
            return false;
        }

        $sessionStore = $this->getActiveCacheBackedSessionStore();

        return $sessionStore !== null && $key === $sessionStore->getId();
    }

    private function getActiveCacheBackedSessionStore(): ?Session
    {
        $container = $this->container();

        if (!$container->resolved('session') || !class_exists(CacheBasedSessionHandler::class)) {
            return null;
        }

        try {
            $sessionManager = $container->make('session');

            if (!method_exists($sessionManager, 'getDrivers')) {
                return null;
            }

            $sessionDrivers = $sessionManager->getDrivers();
            $defaultSessionDriver = method_exists($sessionManager, 'getDefaultDriver')
                ? $sessionManager->getDefaultDriver()
                : null;

            if (is_string($defaultSessionDriver) && isset($sessionDrivers[$defaultSessionDriver]) && $this->isCacheBackedSessionStore($sessionDrivers[$defaultSessionDriver])) {
                return $sessionDrivers[$defaultSessionDriver];
            }

            foreach ($sessionDrivers as $sessionStore) {
                if ($this->isCacheBackedSessionStore($sessionStore)) {
                    return $sessionStore;
                }
            }
        } catch (\Exception $e) {
            return null;
        }

        return null;
    }

    /**
     * @param mixed $sessionStore
     */
    private function isCacheBackedSessionStore($sessionStore): bool
    {
        return $sessionStore instanceof Session
            && method_exists($sessionStore, 'getHandler')
            && $sessionStore->getHandler() instanceof CacheBasedSessionHandler;
    }

    /**
     * Retrieve the current session key if available.
     */
    private function getSessionKey(): ?string
    {
        $container = $this->container();

        try {
            // A session key is highly unusal to be available when running in the console
            // So we skip trying to get the session key in that case to prevent booting up the session store unnecessarily
            // Doing this anyway can result in unnecessary database connections for example
            // See: https://github.com/getsentry/sentry-laravel/issues/1057
            if (!self::$detectSessionKeyOnConsole && $container instanceof Application && $container->runningInConsole()) {
                return null;
            }

            if ($this->isDetectingSessionKey) {
                return null;
            }

            $this->isDetectingSessionKey = true;

            try {
                if ($container->resolved('session.store')) {
                    /** @var Session $sessionStore */
                    $sessionStore = $this->container()->make('session.store');

                    return $sessionStore->getId();
                }

                $sessionKey = $this->getSessionKeyFromCurrentRequest();

                if ($sessionKey !== null) {
                    return $sessionKey;
                }

                /** @var Session $sessionStore */
                $sessionStore = $this->container()->make('session.store');

                // It is safe for us to get the session ID here without checking if the session is started
                // because getting the session ID does not start the session. In addition we need the ID before
                // the session is started because the cache will retrieve the session ID from the cache before the session
                // is considered started. So if we wait for the session to be started, we will not be able to replace the
                // session key in the cache operation that is being executed to retrieve the session data from the cache.
                return $sessionStore->getId();
            } finally {
                $this->isDetectingSessionKey = false;
            }
        } catch (\Throwable $e) {
            // We can assume the session store is not available here so there is no session key to retrieve
            // We capture a generic exception to avoid breaking the application because some code paths can
            // result in an exception other than the expected `Illuminate\Contracts\Container\BindingResolutionException`
            return null;
        }
    }

    /**
     * Retrieve the session key from the current request cookie if available.
     */
    private function getSessionKeyFromCurrentRequest(): ?string
    {
        $container = $this->container();

        if (!$container->bound('config') || !$container->bound('request')) {
            return null;
        }

        $sessionCookieName = $container->make('config')->get('session.cookie');

        if (!is_string($sessionCookieName) || $sessionCookieName === '') {
            return null;
        }

        $request = $container->make('request');

        if (!isset($request->cookies) || !method_exists($request->cookies, 'get')) {
            return null;
        }

        $sessionKey = $request->cookies->get($sessionCookieName);

        return is_string($sessionKey) && $sessionKey !== '' ? $sessionKey : null;
    }

    /**
     * Replace a session key with a placeholder.
     */
    private function replaceSessionKey(?string $value): string
    {
        if (!is_string($value)) {
            return '{empty key}';
        }

        return $value === $this->getSessionKey() ? '{sessionKey}' : $value;
    }

    /**
     * Replace session keys in an array of keys with placeholders.
     *
     * @param string[] $values
     *
     * @return mixed[]
     */
    private function replaceSessionKeys(array $values): array
    {
        $sessionKey = $this->getSessionKey();

        return array_map(static function ($value) use ($sessionKey) {
            return is_string($value) && $value === $sessionKey ? '{sessionKey}' : $value;
        }, $values);
    }

    /**
     * Normalize the array of keys to a array of only strings.
     *
     * @param string|string[]|array<array-key, mixed> $keyOrKeys
     *
     * @return string[]
     */
    private function normalizeKeyOrKeys($keyOrKeys): array
    {
        if (is_string($keyOrKeys)) {
            return [$keyOrKeys];
        }

        return collect($keyOrKeys)->map(function ($value, $key) {
            return is_string($key) ? $key : $value;
        })->values()->all();
    }
}
