<?php

namespace Sentry\Laravel\Tests\Features;

use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Sentry\Laravel\Tests\TestCase;
use Sentry\Tracing\Span;
use Sentry\Laravel\Features\CacheIntegration;
use RuntimeException;

class CacheIntegrationTest extends TestCase
{
    protected $defaultSetupConfig = [
        'session.driver' => 'array',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Ensure that session keys can be detected in the tests that are running from the console
        CacheIntegration::$detectSessionKeyOnConsole = true;
    }

    public function testCacheBreadcrumbForWriteAndHitIsRecorded(): void
    {
        Cache::put($key = 'foo', 'bar');

        $this->assertEquals("Written: {$key}", $this->getLastSentryBreadcrumb()->getMessage());

        Cache::get('foo');

        $this->assertEquals("Read: {$key}", $this->getLastSentryBreadcrumb()->getMessage());
    }

    public function testCacheBreadcrumbForWriteAndForgetIsRecorded(): void
    {
        Cache::put($key = 'foo', 'bar');

        $this->assertEquals("Written: {$key}", $this->getLastSentryBreadcrumb()->getMessage());

        Cache::forget($key);

        $this->assertEquals("Forgotten: {$key}", $this->getLastSentryBreadcrumb()->getMessage());
    }

    public function testCacheBreadcrumbForMissIsRecorded(): void
    {
        Cache::get($key = 'foo');

        $this->assertEquals("Missed: {$key}", $this->getLastSentryBreadcrumb()->getMessage());
    }

    public function testCacheBreadcrumbIsNotRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.cache' => false,
        ]);

        $this->assertFalse($this->app['config']->get('sentry.breadcrumbs.cache'));

        Cache::get('foo');

        $this->assertEmpty($this->getCurrentSentryBreadcrumbs());
    }

    public function testCacheBreadcrumbReplacesSessionKeyWithPlaceholder(): void
    {
        // Start a session properly in the test environment
        $this->startSession();
        $sessionId = $this->app['session']->getId();

        // Use the session ID as a cache key
        Cache::put($sessionId, 'session-data');

        $breadcrumb = $this->getLastSentryBreadcrumb();
        $this->assertEquals('Written: {sessionKey}', $breadcrumb->getMessage());

        Cache::get($sessionId);

        $breadcrumb = $this->getLastSentryBreadcrumb();
        $this->assertEquals('Read: {sessionKey}', $breadcrumb->getMessage());
    }

    public function testCacheBreadcrumbDoesNotReplaceNonSessionKeys(): void
    {
        Cache::put('regular-key', 'value');

        $breadcrumb = $this->getLastSentryBreadcrumb();
        $this->assertEquals('Written: regular-key', $breadcrumb->getMessage());
    }

    public function testCacheGetSpanIsRecorded(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::get('foo');
        });

        $this->assertEquals('cache.get', $span->getOp());
        $this->assertEquals('foo', $span->getDescription());
        $this->assertEquals(['foo'], $span->getData()['cache.key']);
        $this->assertFalse($span->getData()['cache.hit']);
    }

    public function testCacheGetSpanIsRecordedForBatchOperation(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::get(['foo', 'bar']);
        });

        $this->assertEquals('cache.get', $span->getOp());
        $this->assertEquals('foo, bar', $span->getDescription());
        $this->assertEquals(['foo', 'bar'], $span->getData()['cache.key']);
    }

    public function testCacheGetSpanIsRecordedForMultipleOperation(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::getMultiple(['foo', 'bar']);
        });

        $this->assertEquals('cache.get', $span->getOp());
        $this->assertEquals('foo, bar', $span->getDescription());
        $this->assertEquals(['foo', 'bar'], $span->getData()['cache.key']);
    }

    public function testCacheGetSpanIsRecordedWithCorrectHitData(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::put('foo', 'bar');
            Cache::get('foo');
        });

        $this->assertEquals('cache.get', $span->getOp());
        $this->assertEquals('foo', $span->getDescription());
        $this->assertEquals(['foo'], $span->getData()['cache.key']);
        $this->assertTrue($span->getData()['cache.hit']);
    }

    public function testCachePutSpanIsRecorded(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::put('foo', 'bar', 99);
        });

        $this->assertEquals('cache.put', $span->getOp());
        $this->assertEquals('foo', $span->getDescription());
        $this->assertEquals(['foo'], $span->getData()['cache.key']);
        $this->assertEquals(99, $span->getData()['cache.ttl']);
    }

    public function testCachePutSpanIsRecordedForManyOperation(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::putMany(['foo' => 'bar', 'baz' => 'qux'], 99);
        });

        $this->assertEquals('cache.put', $span->getOp());
        $this->assertEquals('foo, baz', $span->getDescription());
        $this->assertEquals(['foo', 'baz'], $span->getData()['cache.key']);
        $this->assertEquals(99, $span->getData()['cache.ttl']);
    }

    public function testCachePutSpanOmitsTtlWhenEntryNeverExpires(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::forever('foo', 'bar');
        });

        $this->assertEquals('cache.put', $span->getOp());
        $this->assertEquals(['foo'], $span->getData()['cache.key']);
        $this->assertArrayNotHasKey('cache.ttl', $span->getData());
    }

    public function testCacheRemoveSpanIsRecorded(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::forget('foo');
        });

        $this->assertEquals('cache.remove', $span->getOp());
        $this->assertEquals('foo', $span->getDescription());
        $this->assertEquals(['foo'], $span->getData()['cache.key']);
    }

    public function testCacheSpanReplacesSessionKeyWithPlaceholder(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $this->startSession();
        $sessionId = $this->app['session']->getId();

        $span = $this->executeAndReturnMostRecentSpan(function () use ($sessionId) {
            Cache::get($sessionId);
        });

        $this->assertEquals('cache.get', $span->getOp());
        $this->assertEquals('{sessionKey}', $span->getDescription());
        $this->assertEquals(['{sessionKey}'], $span->getData()['cache.key']);
    }

    public function testCacheSpanReplacesMultipleSessionKeysWithPlaceholder(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        // Start a session properly in the test environment
        $this->startSession();
        $sessionId = $this->app['session']->getId();

        $span = $this->executeAndReturnMostRecentSpan(function () use ($sessionId) {
            Cache::get([$sessionId, 'regular-key', $sessionId . '_another']);
        });

        $this->assertEquals('cache.get', $span->getOp());
        $this->assertEquals('{sessionKey}, regular-key, ' . $sessionId . '_another', $span->getDescription());
        $this->assertEquals(['{sessionKey}', 'regular-key', $sessionId . '_another'], $span->getData()['cache.key']);
    }

    public function testCacheBackedSessionReadMissSpanIsRecordedAsSessionGet(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $sessionId = str_repeat('a', 40);
        $session = $this->createCacheBackedSession($sessionId);

        $span = $this->executeAndReturnMostRecentSpan(static function () use ($session) {
            $session->start();
        });

        $this->assertEquals('session.get', $span->getOp());
        $this->assertEquals('{sessionKey}', $span->getDescription());
        $this->assertEquals(['{sessionKey}'], $span->getData()['session.key']);
        $this->assertFalse($span->getData()['session.hit']);
        $this->assertFalse(isset($span->getData()['cache.hit']));
    }

    public function testCacheBackedSessionReadHitSpanAndBreadcrumbAreRecordedAsSession(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $sessionId = str_repeat('a', 40);
        $session = $this->createCacheBackedSession($sessionId);

        Cache::put($sessionId, serialize(['foo' => 'bar']));

        $span = $this->executeAndReturnMostRecentSpan(static function () use ($session) {
            $session->start();
        });

        $this->assertEquals('session.get', $span->getOp());
        $this->assertEquals('{sessionKey}', $span->getDescription());
        $this->assertEquals(['{sessionKey}'], $span->getData()['session.key']);
        $this->assertTrue($span->getData()['session.hit']);

        $breadcrumb = $this->getLastSentryBreadcrumb();
        $this->assertEquals('session', $breadcrumb->getCategory());
        $this->assertEquals('Read: {sessionKey}', $breadcrumb->getMessage());
    }

    public function testCacheBackedSessionWriteSpanIsRecordedAsSessionPut(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $sessionId = str_repeat('a', 40);
        $session = $this->createCacheBackedSession($sessionId);

        $span = $this->executeAndReturnMostRecentSpan(static function () use ($session) {
            $session->put('foo', 'bar');
            $session->save();
        });

        $this->assertEquals('session.put', $span->getOp());
        $this->assertEquals('{sessionKey}', $span->getDescription());
        $this->assertEquals(['{sessionKey}'], $span->getData()['session.key']);
        $this->assertEquals(7200, $span->getData()['session.ttl']);
        $this->assertTrue($span->getData()['session.success']);
        $this->assertFalse(isset($span->getData()['cache.success']));
    }

    public function testCacheBackedSessionDestroySpanIsRecordedAsSessionRemove(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $sessionId = str_repeat('a', 40);
        $session = $this->createCacheBackedSession($sessionId);

        $span = $this->executeAndReturnMostRecentSpan(static function () use ($session) {
            $session->migrate(true);
        });

        $this->assertEquals('session.remove', $span->getOp());
        $this->assertEquals('{sessionKey}', $span->getDescription());
        $this->assertEquals(['{sessionKey}'], $span->getData()['session.key']);
    }

    public function testBatchCacheOperationContainingSessionKeyIsStillRecordedAsCache(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        $sessionId = str_repeat('a', 40);
        $this->createCacheBackedSession($sessionId);

        $span = $this->executeAndReturnMostRecentSpan(static function () use ($sessionId) {
            Cache::get([$sessionId, 'regular-key']);
        });

        $this->assertEquals('cache.get', $span->getOp());
        $this->assertEquals('{sessionKey}, regular-key', $span->getDescription());
        $this->assertEquals(['{sessionKey}', 'regular-key'], $span->getData()['cache.key']);
        $this->assertFalse(isset($span->getData()['session.key']));
    }

    public function testCacheBreadcrumbReplacesSessionKeyFromRequestCookieWithoutResolvingSessionStore(): void
    {
        $sessionId = str_repeat('a', 40);

        $this->app['request']->cookies->set($this->app['config']->get('session.cookie'), $sessionId);

        CacheIntegrationCacheAccessingSessionStore::$constructionCount = 0;

        $this->app->singleton('session.store', static function () {
            CacheIntegrationCacheAccessingSessionStore::$constructionCount++;

            throw new RuntimeException('The session store should not be resolved when the request cookie is available.');
        });

        Cache::get($sessionId);

        $this->assertSame(0, CacheIntegrationCacheAccessingSessionStore::$constructionCount);
        $this->assertEquals('Missed: {sessionKey}', $this->getLastSentryBreadcrumb()->getMessage());
    }

    public function testCacheBreadcrumbUsesResolvedSessionStoreBeforeRequestCookie(): void
    {
        $cookieSessionId = str_repeat('a', 40);

        $this->app['request']->cookies->set($this->app['config']->get('session.cookie'), $cookieSessionId);

        $this->startSession();

        $sessionStoreSessionId = $this->app['session.store']->getId();

        $this->assertNotSame($cookieSessionId, $sessionStoreSessionId);

        Cache::get($sessionStoreSessionId);

        $this->assertEquals('Missed: {sessionKey}', $this->getLastSentryBreadcrumb()->getMessage());
    }

    public function testCacheSessionKeyDetectionDoesNotReenterSessionStoreConstruction(): void
    {
        CacheIntegrationCacheAccessingSessionStore::$cacheKey = 'browser-detect-like-cache-key';
        CacheIntegrationCacheAccessingSessionStore::$constructionCount = 0;

        $this->app->singleton('session.store', static function () {
            return new CacheIntegrationCacheAccessingSessionStore();
        });

        Cache::get('outer-cache-key');

        $this->assertSame(1, CacheIntegrationCacheAccessingSessionStore::$constructionCount);
        $this->assertEquals('Missed: outer-cache-key', $this->getLastSentryBreadcrumb()->getMessage());
    }

    public function testCacheOperationDoesNotStartSessionPrematurely(): void
    {
        $this->markSkippedIfTracingEventsNotAvailable();

        // Don't start a session to ensure it's not started

        $span = $this->executeAndReturnMostRecentSpan(function () {
            Cache::get('some-key');
        });

        // Check that session was not started
        $this->assertFalse($this->app['session']->isStarted());

        // And the key should not be replaced
        $this->assertEquals('some-key', $span->getDescription());
    }

    public function testRedisParametersAreRecordedByDefault(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
        ]);

        $span = $this->executeRedisCommandAndReturnSpan();

        $this->assertSame('SET foo', $span->getDescription());
        $this->assertSame(['foo', 'bar'], $span->getData()['db.redis.parameters']);
    }

    public function testRedisParametersAreNotRecordedWhenDatabaseQueryDataIsDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
            'sentry.data_collection' => [
                'database_query_data' => false,
            ],
        ]);

        $span = $this->executeRedisCommandAndReturnSpan();

        $this->assertArrayNotHasKey('db.redis.parameters', $span->getData());
    }

    public function testRedisQueueClassJobPayloadsAreFiltered(): void
    {
        $script = "redis.call('rpush', KEYS[1], ARGV[1])\nredis.call('rpush', KEYS[2], 1)";
        $payload = json_encode([
            'uuid' => '9c348bad',
            'displayName' => 'App\\Jobs\\SendInvoice',
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'data' => [
                'commandName' => 'App\\Jobs\\SendInvoice',
                'command' => 'a:2:{s:7:"orderId";i:5496;s:8:"password";s:7:"hunter2";}',
            ],
        ]);

        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
            'sentry.data_collection' => [
                'database_query_data' => true,
                'queues' => true,
            ],
        ]);

        // PhpRedis EVAL format
        $phpRedisEvalSpan = $this->executeRedisCommandAndReturnSpan('eval', [
            $script,
            ['queues:default', 'queues:default:notify', $payload],
            2,
        ]);

        $this->assertSame(
            [$script, ['queues:default', 'queues:default:notify', '[Filtered]'], 2],
            $phpRedisEvalSpan->getData()['db.redis.parameters']
        );

        // Predis EVAL format
        $predisEvalSpan = $this->executeRedisCommandAndReturnSpan('eval', [
            $script,
            2,
            'queues:default',
            'queues:default:notify',
            $payload,
        ]);

        $this->assertSame(
            [$script, 2, 'queues:default', 'queues:default:notify', '[Filtered]'],
            $predisEvalSpan->getData()['db.redis.parameters']
        );

        // ZREM deleteReserved
        $zremSpan = $this->executeRedisCommandAndReturnSpan('zrem', ['queues:default:reserved', $payload]);

        $this->assertSame(['queues:default:reserved', '[Filtered]'], $zremSpan->getData()['db.redis.parameters']);
    }

    public function testRedisArrayJobPayloadRespectsQueuesOptionAndDenyList(): void
    {
        $script = "redis.call('rpush', KEYS[1], ARGV[1])\nredis.call('rpush', KEYS[2], 1)";
        $payload = json_encode([
            'uuid' => '9c348bad',
            'displayName' => 'App\\Jobs\\SendInvoice@handle',
            'job' => 'App\\Jobs\\SendInvoice@handle',
            'data' => [
                'orderId' => 5496,
                'password' => 'hunter2',
            ],
        ]);

        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
            'sentry.data_collection' => [
                'database_query_data' => true,
                'queues' => false,
            ],
        ]);

        $spanWhenQueuesOff = $this->executeRedisCommandAndReturnSpan('eval', [
            $script,
            ['queues:default', 'queues:default:notify', $payload],
            2,
        ]);

        $this->assertSame(
            [$script, ['queues:default', 'queues:default:notify', '[Filtered]'], 2],
            $spanWhenQueuesOff->getData()['db.redis.parameters']
        );

        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
            'sentry.data_collection' => [
                'database_query_data' => true,
                'queues' => true,
            ],
        ]);

        $spanWhenQueuesOn = $this->executeRedisCommandAndReturnSpan('eval', [
            $script,
            ['queues:default', 'queues:default:notify', $payload],
            2,
        ]);

        $recordedPayload = json_decode($spanWhenQueuesOn->getData()['db.redis.parameters'][1][2], true);

        $this->assertSame(5496, $recordedPayload['data']['orderId']);
        $this->assertSame('[Filtered]', $recordedPayload['data']['password']);
    }

    public function testRedisSensitiveKeyValuesAndAuthAreFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
        ]);

        $setexSpan = $this->executeRedisCommandAndReturnSpan('setex', [
            'cache:session-of-account-7',
            600,
            'a:2:{s:9:"api_token";s:14:"canary-command";s:8:"password";s:7:"hunter2";}',
        ]);

        $this->assertSame(
            ['cache:session-of-account-7', 600, '[Filtered]'],
            $setexSpan->getData()['db.redis.parameters']
        );

        $hmsetSpan = $this->executeRedisCommandAndReturnSpan('hmset', [
            'user:1',
            ['password' => 'hunter2', 'name' => 'Alice', 'meta' => new \stdClass()],
        ]);

        $this->assertSame(
            ['user:1', ['password' => '[Filtered]', 'name' => 'Alice', 'meta' => '[Filtered]']],
            $hmsetSpan->getData()['db.redis.parameters']
        );

        $sensitiveHmsetSpan = $this->executeRedisCommandAndReturnSpan('hmset', [
            'session:1',
            ['name' => 'Alice'],
        ]);

        $this->assertSame(
            ['session:1', '[Filtered]'],
            $sensitiveHmsetSpan->getData()['db.redis.parameters']
        );

        $authSpan = $this->executeRedisCommandAndReturnSpan('auth', ['default', 'super-secret-password']);

        $this->assertSame('AUTH', $authSpan->getDescription());
        $this->assertSame(['[Filtered]', '[Filtered]'], $authSpan->getData()['db.redis.parameters']);
    }

    public function testRedisHashFieldAndMultiSetPositionalValuesAreFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
        ]);

        $hsetSpan = $this->executeRedisCommandAndReturnSpan('hset', [
            'customer:1',
            'password',
            'hunter2',
        ]);

        $this->assertSame(
            ['customer:1', 'password', '[Filtered]'],
            $hsetSpan->getData()['db.redis.parameters']
        );

        $multiHsetSpan = $this->executeRedisCommandAndReturnSpan('hset', [
            'customer:1',
            'name',
            'Alice',
            'password',
            'hunter2',
        ]);

        $this->assertSame(
            ['customer:1', 'name', 'Alice', 'password', '[Filtered]'],
            $multiHsetSpan->getData()['db.redis.parameters']
        );

        $hsetnxSpan = $this->executeRedisCommandAndReturnSpan('hsetnx', [
            'customer:1',
            'api_token',
            'tok-123',
        ]);

        $this->assertSame(
            ['customer:1', 'api_token', '[Filtered]'],
            $hsetnxSpan->getData()['db.redis.parameters']
        );

        $positionalHmsetSpan = $this->executeRedisCommandAndReturnSpan('hmset', [
            'customer:1',
            'name',
            'Alice',
            'password',
            'hunter2',
        ]);

        $this->assertSame(
            ['customer:1', 'name', 'Alice', 'password', '[Filtered]'],
            $positionalHmsetSpan->getData()['db.redis.parameters']
        );

        $msetSpan = $this->executeRedisCommandAndReturnSpan('mset', [
            'name:1',
            'Alice',
            'password:1',
            'hunter2',
        ]);

        $this->assertSame(
            ['name:1', 'Alice', 'password:1', '[Filtered]'],
            $msetSpan->getData()['db.redis.parameters']
        );

        $msetnxSpan = $this->executeRedisCommandAndReturnSpan('msetnx', [
            'password:1',
            'hunter2',
            'name:1',
            'Alice',
        ]);

        $this->assertSame(
            ['password:1', '[Filtered]', 'name:1', 'Alice'],
            $msetnxSpan->getData()['db.redis.parameters']
        );
    }

    public function testRedisEvalArgumentsAreFilteredAgainstSensitiveKeys(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
        ]);

        $script = "return redis.call('set', KEYS[1], ARGV[1], 'EX', 120)";

        // phpredis EVAL format: [$script, [...keys, ...args], $numKeys]
        $phpredisEvalSpan = $this->executeRedisCommandAndReturnSpan('eval', [
            $script,
            ['auskunft:password-reset:1', 'synthetic-reset-secret', 120],
            1,
        ]);

        $this->assertSame(
            [$script, ['auskunft:password-reset:1', '[Filtered]', 120], 1],
            $phpredisEvalSpan->getData()['db.redis.parameters']
        );

        // phpredis EVALSHA format with multiple keys where one is sensitive
        $phpredisEvalshaSpan = $this->executeRedisCommandAndReturnSpan('evalsha', [
            'sha1-digest',
            ['counter:1', 'api-token:1', 'tok-secret'],
            2,
        ]);

        $this->assertSame(
            ['sha1-digest', ['counter:1', 'api-token:1', '[Filtered]'], 2],
            $phpredisEvalshaSpan->getData()['db.redis.parameters']
        );

        // Predis EVAL format: [$script, $numKeys, ...keys, ...args]
        $predisEvalSpan = $this->executeRedisCommandAndReturnSpan('eval', [
            $script,
            1,
            'password-reset:1',
            'synthetic-reset-secret',
            120,
        ]);

        $this->assertSame(
            [$script, 1, 'password-reset:1', '[Filtered]', 120],
            $predisEvalSpan->getData()['db.redis.parameters']
        );

        // Non-sensitive EVAL keys keep their arguments intact
        $nonSensitiveEvalSpan = $this->executeRedisCommandAndReturnSpan('eval', [
            $script,
            ['rate-limit:1', 'hit', 60],
            1,
        ]);

        $this->assertSame(
            [$script, ['rate-limit:1', 'hit', 60], 1],
            $nonSensitiveEvalSpan->getData()['db.redis.parameters']
        );
    }

    public function testRedisActiveSessionKeyAndValueAreFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.redis_commands' => true,
        ]);

        $this->startSession();
        $sessionId = $this->app['session']->getId();

        $span = $this->executeRedisCommandAndReturnSpan('setex', [
            $sessionId,
            7200,
            'a:1:{s:5:"_token";s:10:"csrf-value";}',
        ]);

        $this->assertSame('SETEX {sessionKey}', $span->getDescription());
        $this->assertSame(['{sessionKey}', 7200, '[Filtered]'], $span->getData()['db.redis.parameters']);
    }

    /**
     * @param array<int|string, mixed> $parameters
     */
    private function executeRedisCommandAndReturnSpan(string $command = 'set', array $parameters = ['foo', 'bar']): Span
    {
        return $this->executeAndReturnMostRecentSpan(function () use ($command, $parameters) {
            $this->dispatchLaravelEvent(new CommandExecuted($command, $parameters, 1.0, Mockery::mock(Connection::class, [
                'getName' => 'default',
            ])));
        });
    }

    private function markSkippedIfTracingEventsNotAvailable(): void
    {
        if (class_exists(RetrievingKey::class)) {
            return;
        }

        $this->markTestSkipped('The required cache events are not available in this Laravel version');
    }

    private function executeAndReturnMostRecentSpan(callable $callable): Span
    {
        $transaction = $this->startTransaction();

        $callable();

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertTrue(count($spans) >= 2);

        return array_pop($spans);
    }

    private function createCacheBackedSession(string $sessionId): Store
    {
        $sessionDriver = 'cache-backed-test';

        $this->app['session']->extend($sessionDriver, function ($app) {
            return new CacheBasedSessionHandler($app['cache']->store('array'), 120);
        });

        $this->app['config']->set('session.driver', $sessionDriver);
        $this->app['session']->forgetDrivers();

        /** @var Store $session */
        $session = $this->app['session']->driver();
        $session->setId($sessionId);

        return $session;
    }
}

class CacheIntegrationCacheAccessingSessionStore extends Store
{
    /** @var int */
    public static $constructionCount = 0;

    /** @var string */
    public static $cacheKey = 'browser-detect-like-cache-key';

    public function __construct()
    {
        self::$constructionCount++;

        if (self::$constructionCount > 3) {
            throw new RuntimeException('Session store construction re-entered too many times.');
        }

        Cache::remember(self::$cacheKey, 60, static function () {
            return 'bot-detection-result';
        });

        parent::__construct('laravel_session', new NullSessionHandler);
    }
}
