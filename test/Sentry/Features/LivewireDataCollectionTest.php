<?php

namespace Sentry\Laravel\Tests\Features;

use Livewire\EventBus;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Sentry\Breadcrumb;
use Sentry\Laravel\Tests\TestCase;

class LivewireDataCollectionTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(Livewire::class)) {
            $this->markTestSkipped('Livewire is not installed.');
        }

        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [
            LivewireServiceProvider::class,
        ]);
    }

    public function testDataIsNotCollectedByDefault(): void
    {
        $this->assertNoDataIsCollected([]);
    }

    public function testDataIsNotCollectedWhenIncomingRequestBodiesAreDisabled(): void
    {
        $this->assertNoDataIsCollected([
            'sentry.data_collection' => [
                'http_bodies' => ['outgoingRequest'],
            ],
        ]);
    }

    public function testDataIsNotCollectedWhenRequestBodySizeIsNone(): void
    {
        $this->assertNoDataIsCollected([
            'sentry.data_collection' => [],
            'sentry.max_request_body_size' => 'none',
        ]);
    }

    public function testDataIsCollectedWithDefaultPii(): void
    {
        $breadcrumbs = $this->collectBreadcrumbs([
            'sentry.send_default_pii' => true,
        ]);

        $this->assertSame(['name' => 'Jane', 'password' => 'hunter2'], $breadcrumbs['mount']);

        if (!class_exists(EventBus::class)) {
            $this->assertStringContainsString('jane@example.com', json_encode($breadcrumbs['booted']));

            return;
        }

        $this->assertSame(['name' => 'Jane', 'password' => 'hunter2'], $breadcrumbs['hydrate']);
        $this->assertSame(['$email' => 'jane@example.com', '$apiToken' => 'abc123'], $breadcrumbs['call']);
    }

    public function testSensitiveKeysAreFilteredWithDataCollection(): void
    {
        $breadcrumbs = $this->collectBreadcrumbs([
            'sentry.data_collection' => [],
        ]);

        $this->assertSame(['name' => 'Jane', 'password' => '[Filtered]'], $breadcrumbs['mount']);

        if (!class_exists(EventBus::class)) {
            $this->assertSame([], $breadcrumbs['booted']);

            return;
        }

        $this->assertSame(['name' => 'Jane', 'password' => '[Filtered]'], $breadcrumbs['hydrate']);
        $this->assertSame(['$email' => 'jane@example.com', '$apiToken' => '[Filtered]'], $breadcrumbs['call']);
    }

    private function assertNoDataIsCollected(array $config): void
    {
        $breadcrumbs = $this->collectBreadcrumbs($config);

        $this->assertEqualsCanonicalizing(
            class_exists(EventBus::class) ? ['mount', 'hydrate', 'call'] : ['mount', 'booted'],
            array_keys($breadcrumbs)
        );

        foreach ($breadcrumbs as $metadata) {
            $this->assertSame([], $metadata);
        }
    }

    /**
     * @return array<string, array<string, mixed>> The breadcrumb metadata keyed by the component event
     */
    private function collectBreadcrumbs(array $config): array
    {
        $this->resetApplicationWithConfig($config);

        Livewire::component('sentry-test', LivewireDataCollectionTestComponent::class);

        // Livewire 2 does not add this header in tests, and the integration only records the updates of a Livewire request
        $this->app->rebinding('request', static function ($app, $request) {
            $request->headers->set('X-Livewire', 'true');
        });

        Livewire::test('sentry-test', ['name' => 'Jane', 'password' => 'hunter2'])
            ->call('save', 'jane@example.com', 'abc123');

        $metadata = [];

        /** @var Breadcrumb $breadcrumb */
        foreach ($this->getCurrentSentryBreadcrumbs() as $breadcrumb) {
            if ($breadcrumb->getCategory() === 'livewire') {
                preg_match('/^Component (\w+): /', $breadcrumb->getMessage(), $matches);

                $metadata[$matches[1]] = $breadcrumb->getMetadata();
            }
        }

        return $metadata;
    }
}
