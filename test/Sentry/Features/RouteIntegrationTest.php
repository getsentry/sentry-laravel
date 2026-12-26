<?php

namespace Sentry\Laravel\Tests\Features;

use Illuminate\Routing\Router;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Sentry\Laravel\Tests\TestCase;
use Sentry\Profiling\Profile;
use Sentry\Profiling\ProfilerInterface;

class RouteIntegrationTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->group(['prefix' => 'sentry'], function (Router $router): void {
            $router->get('/ok', function () {
                return 'ok';
            });

            $router->get('/abort/{code}', function (int $code): void {
                abort($code);
            });
        });

        foreach (['/horizon/api/stats', '/telescope/{view?}', '/_debugbar/open', '/horizontal'] as $uri) {
            $router->get($uri, function () {
                return 'ok';
            });
        }
    }

    /**
     * @define-env envSamplingAllTransactions
     *
     * @dataProvider developmentToolRouteDataProvider
     */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testTransactionIsDroppedForDevelopmentToolRoutesByDefault(string $uri, int $expectedTransactionCount): void
    {
        $this->get($uri)->assertOk();

        $this->assertSentryTransactionCount($expectedTransactionCount);
    }

    public static function developmentToolRouteDataProvider(): iterable
    {
        yield 'horizon' => ['/horizon/api/stats', 0];
        yield 'telescope' => ['/telescope', 0];
        yield 'debugbar' => ['/_debugbar/open', 0];
        yield 'route only sharing the start of its name' => ['/horizontal', 1];
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testTransactionIsRecordedForRoute(): void
    {
        $this->get('/sentry/ok')->assertOk();

        $this->assertSentryTransactionCount(1);
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testTransactionIsRecordedForNotFound(): void
    {
        $this->get('/sentry/abort/404')->assertNotFound();

        $this->assertSentryTransactionCount(1);
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testTransactionIsDroppedForUndefinedRoute(): void
    {
        $this->get('/sentry/non-existent-route')->assertNotFound();

        $this->assertSentryTransactionCount(0);
    }

    public function testProfilerIsReleasedForUndefinedRoute(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.profiles_sample_rate' => 1.0,
            'sentry.profiler_factory' => static function (): ProfilerInterface {
                return new RouteIntegrationTestProfiler();
            },
        ]);

        RouteIntegrationTestProfiler::$released = false;

        $this->get('/sentry/non-existent-route')->assertNotFound();

        $this->assertSentryTransactionCount(0);
        $this->assertTrue(RouteIntegrationTestProfiler::$released);
    }
}

class RouteIntegrationTestProfiler implements ProfilerInterface
{
    /** @var bool */
    public static $released = false;

    public function start(): void
    {
    }

    public function stop(): void
    {
    }

    public function getProfile(): ?Profile
    {
        return null;
    }

    public function __destruct()
    {
        self::$released = true;
    }
}
