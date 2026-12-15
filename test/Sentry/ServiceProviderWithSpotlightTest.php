<?php

namespace Sentry\Laravel\Tests;

use Illuminate\Contracts\Http\Kernel as HttpKernelInterface;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Events\RouteMatched;
use Sentry\Laravel\BaseServiceProvider;
use Sentry\Laravel\Http\SetRequestMiddleware;
use Sentry\Laravel\Sentry;
use Sentry\Laravel\Tracing\Middleware as TracingMiddleware;

class ServiceProviderWithSpotlightTest extends TestCase
{
    /** @var array<string, mixed> */
    protected $defaultSetupConfig = [
        'sentry.dsn' => null,
        'sentry_test.override_dsn' => true,
    ];

    /**
     * @dataProvider enabledSpotlightValuesDataProvider
     *
     * @param bool|string $spotlight
     */
    public function testServiceProvidersBootWhenSpotlightIsEnabled($spotlight, string $expectedSpotlightUrl): void
    {
        $this->resetApplicationWithConfig([
            'sentry.spotlight' => $spotlight,
        ]);

        $options = $this->getSentryClientFromContainer()->getOptions();

        $this->assertNull($options->getDsn());
        $this->assertTrue($options->isSpotlightEnabled());
        $this->assertSame($expectedSpotlightUrl, $options->getSpotlightUrl());

        $this->assertTrue(app('events')->hasListeners(RouteMatched::class));
        $this->assertTrue(app('events')->hasListeners(TransactionBeginning::class));

        $httpKernel = app(HttpKernelInterface::class);
        $this->assertInstanceOf(HttpKernel::class, $httpKernel);
        $this->assertTrue($httpKernel->hasMiddleware(SetRequestMiddleware::class));
        $this->assertTrue($httpKernel->hasMiddleware(TracingMiddleware::class));
    }

    /**
     * @return iterable<string, array{0: bool|string, 1: string}>
     */
    public static function enabledSpotlightValuesDataProvider(): iterable
    {
        yield 'boolean true' => [true, 'http://localhost:8969/stream'];
        yield 'string true' => ['true', 'http://localhost:8969/stream'];
        yield 'string 1' => ['1', 'http://localhost:8969/stream'];
        yield 'custom base URL' => ['http://localhost:9999', 'http://localhost:9999/stream'];
        yield 'custom stream URL' => ['http://spotlight.local:8969/custom-stream', 'http://spotlight.local:8969/custom-stream'];
    }

    /**
     * @dataProvider disabledSpotlightValuesDataProvider
     *
     * @param bool|string|null $spotlight
     */
    public function testServiceProvidersDoNotBootWhenSpotlightIsDisabled($spotlight): void
    {
        $this->resetApplicationWithConfig([
            'sentry.spotlight' => $spotlight,
        ]);

        $options = $this->getSentryClientFromContainer()->getOptions();

        $this->assertNull($options->getDsn());
        $this->assertFalse($options->isSpotlightEnabled());

        $this->assertFalse(app('events')->hasListeners(RouteMatched::class));
        $this->assertFalse(app('events')->hasListeners(TransactionBeginning::class));

        $httpKernel = app(HttpKernelInterface::class);
        $this->assertInstanceOf(HttpKernel::class, $httpKernel);
        $this->assertFalse($httpKernel->hasMiddleware(SetRequestMiddleware::class));
        $this->assertFalse($httpKernel->hasMiddleware(TracingMiddleware::class));
    }

    /**
     * @return iterable<string, array{0: bool|string|null}>
     */
    public static function disabledSpotlightValuesDataProvider(): iterable
    {
        yield 'boolean false' => [false];
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'string false' => ['false'];
        yield 'string 0' => ['0'];
        yield 'invalid URL' => ['not-a-valid-url'];
    }

    public function testServiceProvidersBootWhenSpotlightUrlIsSetViaServerEnv(): void
    {
        $hadServerValue = array_key_exists('SENTRY_SPOTLIGHT', $_SERVER);
        $previousServerValue = $_SERVER['SENTRY_SPOTLIGHT'] ?? null;

        $_SERVER['SENTRY_SPOTLIGHT'] = 'http://localhost:9999';

        try {
            $this->refreshApplication();

            $options = $this->getSentryClientFromContainer()->getOptions();

            $this->assertNull($options->getDsn());
            $this->assertTrue($options->isSpotlightEnabled());
            $this->assertSame('http://localhost:9999/stream', $options->getSpotlightUrl());

            $this->assertTrue(app('events')->hasListeners(RouteMatched::class));
            $this->assertTrue(app('events')->hasListeners(TransactionBeginning::class));
        } finally {
            if ($hadServerValue) {
                $_SERVER['SENTRY_SPOTLIGHT'] = $previousServerValue;
            } else {
                unset($_SERVER['SENTRY_SPOTLIGHT']);
            }
        }
    }

    public function testHasSpotlightEnabledFallbackWhenSentryIsNotBound(): void
    {
        $app = $this->app;
        $app->forgetInstance(Sentry::class);
        unset($app[Sentry::class]);

        $provider = new class($app) extends BaseServiceProvider {
            public function checkSpotlightEnabled(): bool
            {
                return $this->hasSpotlightEnabled();
            }
        };

        $app['config']->set('sentry.spotlight', 'http://localhost:9999');
        $this->assertTrue($provider->checkSpotlightEnabled());

        $app['config']->set('sentry.spotlight', true);
        $this->assertTrue($provider->checkSpotlightEnabled());

        $app['config']->set('sentry.spotlight', 'false');
        $this->assertFalse($provider->checkSpotlightEnabled());

        $app['config']->set('sentry.spotlight', 'not-a-valid-url');
        $this->assertFalse($provider->checkSpotlightEnabled());

        $app['config']->set('sentry.spotlight', false);
        $this->assertFalse($provider->checkSpotlightEnabled());
    }
}
