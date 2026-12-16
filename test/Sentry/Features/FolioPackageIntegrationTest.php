<?php

namespace Sentry\Laravel\Tests\Features;

use Laravel\Folio\Folio;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Sentry\EventType;
use Sentry\Laravel\Integration;
use Illuminate\Config\Repository;
use Sentry\Laravel\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Laravel\Folio\FolioServiceProvider;

class FolioPackageIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(Folio::class)) {
            $this->markTestSkipped('Laravel Folio package is not installed.');
        }

        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [
            FolioServiceProvider::class,
        ]);
    }

    protected function defineRoutes($router): void
    {
        $folioStubPath = __DIR__ . '/../../stubs/folio';

        Folio::route($folioStubPath);

        Folio::path($folioStubPath)->uri('/folio');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        tap($app['config'], static function (Repository $config) {
            // This is done to prevent noise from the database queries in the breadcrumbs
            $config->set('sentry.breadcrumbs.sql_queries', false);

            // This is done to prevent noise from framework deprecation logs in the breadcrumbs
            $config->set('sentry.breadcrumbs.logs', false);

            $config->set('database.default', 'inmemory');
            $config->set('database.connections.inmemory', [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ]);
        });
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadLaravelMigrations();
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testFolioCatchAllRouteCreatesTransaction(): void
    {
        $this->get('/')->assertOk();

        $this->assertSentryTransactionCount(1);

        $transaction = $this->getLastSentryEvent();

        $this->assertEquals('GET /index', $transaction->getTransaction());
        $this->assertEquals(EventType::transaction(), $transaction->getType());
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testFolioCatchAllRouteWithoutHandlerDropsTransaction(): void
    {
        $this->get('/non-existing-route')->assertNotFound();

        $this->assertSentryTransactionCount(0);
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testFolioCatchAllRouteThrowingNotFoundDropsTransaction(): void
    {
        $this->get('/user/420')->assertNotFound();

        // Unfortunately it's not possible to detect a matching route since the Folio router bails early
        // So even though the `/user/[id].blade.php` view exists we can't detect it and thus drop the transaction
        $this->assertSentryTransactionCount(0);
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testFolioPathRouteCreatesTransaction(): void
    {
        $this->get('/folio')->assertOk();

        $this->assertSentryTransactionCount(1);

        $transaction = $this->getLastSentryEvent();

        $this->assertEquals('GET /folio/index', $transaction->getTransaction());
        $this->assertEquals(EventType::transaction(), $transaction->getType());
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testFolioPathRouteWithoutHandlerDropsTransaction(): void
    {
        $this->get('/folio/non-existing-route')->assertNotFound();

        $this->assertSentryTransactionCount(0);
    }

    /** @define-env envSamplingAllTransactions */
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testFolioPathRouteThrowingNotFoundDropsTransaction(): void
    {
        $this->get('/folio/user/420')->assertNotFound();

        // Unfortunately it's not possible to detect a matching route since the Folio router bails early
        // So even though the `/user/[id].blade.php` view exists we can't detect it and thus drop the transaction
        $this->assertSentryTransactionCount(0);
    }

    public function testFolioBreadcrumbIsRecorded(): void
    {
        $this->get('/folio');

        $this->assertCount(1, $this->getCurrentSentryBreadcrumbs());

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertEquals('folio.route', $lastBreadcrumb->getCategory());
        $this->assertEquals('navigation', $lastBreadcrumb->getType());
        $this->assertEquals('GET /folio/index', $lastBreadcrumb->getMessage());
    }

    public function testFolioRouteUpdatesIntegrationTransaction(): void
    {
        $this->get('/folio/post/123')->assertOk();

        $this->assertEquals('GET /folio/post/{id}', Integration::getTransaction());
    }

    public function testFolioRouteUpdatesPerformanceTransaction(): void
    {
        $transaction = $this->startTransaction();

        $this->get('/folio/post/123')->assertOk();

        $this->assertEquals('GET /folio/post/{id}', $transaction->getName());
        $this->assertSame('/folio/post/{id}', $transaction->getData()['http.route']);
    }

    public function testFolioTransactionNameForRouteWithSingleSegmentParamater(): void
    {
        $this->get('/folio/post/123')->assertOk();

        $this->assertEquals('GET /folio/post/{id}', Integration::getTransaction());
    }

    public function testFolioTransactionNameForRouteWithMultipleSegmentParameter(): void
    {
        $this->get('/folio/posts/1/2/3')->assertOk();

        $this->assertEquals('GET /folio/posts/{...ids}', Integration::getTransaction());
    }

    public function testFolioTransactionNameForRouteWithRouteModelBoundSegmentParameter(): void
    {
        $user = FolioPackageIntegrationUserModel::create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'secret',
        ]);

        $this->get("/folio/user/{$user->id}")->assertOk();

        // This looks a little odd, but that is because we want to make the route model binding work in our tests.
        // Normally this would look like `/folio/user/{User}` instead, see: https://laravel.com/docs/10.x/folio#route-model-binding.
        $this->assertEquals('GET /folio/user/{.Sentry.Laravel.Tests.Features.FolioPackageIntegrationUserModel}', Integration::getTransaction());
    }
}

class FolioPackageIntegrationUserModel extends Model
{
    protected $table = 'users';
    protected $guarded = false;
}
