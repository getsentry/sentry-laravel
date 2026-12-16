<?php

namespace Sentry\Laravel\Tests\Features;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Sentry\Laravel\Tests\TestCase;
use Sentry\Tracing\Span;

class DatabaseIntegrationTest extends TestCase
{
    protected function usesMySQL($app): void
    {
        $app['config']->set('database.default', 'mysql');
        $app['config']->set('database.connections.mysql', [
            'driver' => 'mysql',
            'host' => 'host-mysql',
            'port' => 3306,
            'username' => 'user-mysql',
            'password' => 'password',
            'database' => 'db-mysql',
        ]);
    }

    protected function usesMySQLFromUrl($app): void
    {
        $app['config']->set('database.default', 'mysqlurl');
        $app['config']->set('database.connections.mysqlurl', [
            'driver' => 'mysql',
            'url' => 'mysql://user-mysqlurl:password@host-mysqlurl:3307/db-mysqlurl',
        ]);
    }

    protected function usesMySQLWithStringPort($app): void
    {
        $app['config']->set('database.default', 'mysql_string_port');
        $app['config']->set('database.connections.mysql_string_port', [
            'driver' => 'mysql',
            'host' => 'host-mysql',
            'port' => ' 5432 ',
            'username' => 'user-mysql',
            'password' => 'password',
            'database' => 'db-mysql',
        ]);
    }

    protected function usesMySQLWithInvalidPort($app): void
    {
        $app['config']->set('database.default', 'mysql_invalid_port');
        $app['config']->set('database.connections.mysql_invalid_port', [
            'driver' => 'mysql',
            'host' => 'host-mysql',
            'port' => 'invalid',
            'username' => 'user-mysql',
            'password' => 'password',
            'database' => 'db-mysql',
        ]);
    }

    protected function usesMySQLWithEmptyPort($app): void
    {
        $app['config']->set('database.default', 'mysql_empty_port');
        $app['config']->set('database.connections.mysql_empty_port', [
            'driver' => 'mysql',
            'host' => 'host-mysql',
            'port' => '',
            'username' => 'user-mysql',
            'password' => 'password',
            'database' => 'db-mysql',
        ]);
    }

    protected function usesInMemorySqlite($app): void
    {
        $app['config']->set('database.default', 'inmemory');
        $app['config']->set('database.connections.inmemory', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
    }

    /**
     * @define-env usesMySQL
     */
    #[DefineEnvironment('usesMySQL')]
    public function testSpanIsCreatedForMySQLConnectionQuery(): void
    {
        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT "mysql"'
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertEquals('db.sql.query', $span->getOp());
        $this->assertEquals('host-mysql', $span->getData()['server.address']);
        $this->assertSame(3306, $span->getData()['server.port']);
    }

    /**
     * @define-env usesMySQLFromUrl
     */
    #[DefineEnvironment('usesMySQLFromUrl')]
    public function testSpanIsCreatedForMySQLUrlConnectionQuery(): void
    {
        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT "mysqlurl"'
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertEquals('db.sql.query', $span->getOp());
        $this->assertEquals('host-mysqlurl', $span->getData()['server.address']);
        $this->assertSame(3307, $span->getData()['server.port']);
    }

    /**
     * @define-env usesMySQLWithStringPort
     */
    #[DefineEnvironment('usesMySQLWithStringPort')]
    public function testStringPortIsNormalizedToInteger(): void
    {
        $span = $this->executeQueryAndRetrieveSpan('SELECT 1');

        $this->assertSame(5432, $span->getData()['server.port']);
    }

    /**
     * @define-env usesMySQLWithEmptyPort
     */
    #[DefineEnvironment('usesMySQLWithEmptyPort')]
    public function testEmptyStringPortIsNormalizedToNull(): void
    {
        $span = $this->executeQueryAndRetrieveSpan('SELECT 1');

        $this->assertNull($span->getData()['server.port']);
    }

    /**
     * @define-env usesMySQLWithInvalidPort
     */
    #[DefineEnvironment('usesMySQLWithInvalidPort')]
    public function testInvalidPortIsNormalizedToNull(): void
    {
        $span = $this->executeQueryAndRetrieveSpan('SELECT 1');

        $this->assertNull($span->getData()['server.port']);
    }

    /**
     * @define-env usesInMemorySqlite
     */
    #[DefineEnvironment('usesInMemorySqlite')]
    public function testSpanIsCreatedForSqliteConnectionQuery(): void
    {
        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT "inmemory"'
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertEquals('db.sql.query', $span->getOp());
        $this->assertNull($span->getData()['server.address']);
        $this->assertNull($span->getData()['server.port']);
    }

    public function testSqlQueryDataIsRecorded(): void
    {
        $span = $this->executeQueryAndRetrieveSpan(
            'SELECT %',
            [1, 'foo']
        );

        $this->assertSame(1, $span->getData()['db.query.parameter.0']);
        $this->assertSame('foo', $span->getData()['db.query.parameter.1']);
    }

    public function testSensitiveSqlQueryDataIsFiltered(): void
    {
        $span = $this->executeQueryAndRetrieveSpan(
            'SELECT %',
            ['email' => 'foo@example.com', 'api_token' => 'secret']
        );

        $this->assertSame('foo@example.com', $span->getData()['db.query.parameter.email']);
        $this->assertSame('[Filtered]', $span->getData()['db.query.parameter.api_token']);
    }

    public function testSqlQueryDataIsNotRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => [
                'database_query_data' => false,
            ],
        ]);

        $span = $this->executeQueryAndRetrieveSpan(
            'SELECT %',
            ['1']
        );

        $this->assertArrayNotHasKey('db.query.parameter.0', $span->getData());
    }

    public function testSqlOriginIsResolvedWhenEnabledAndOverTreshold(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.sql_origin' => true,
            'sentry.tracing.sql_origin_threshold_ms' => 10,
        ]);

        $span = $this->executeQueryAndRetrieveSpan('SELECT 1', [], 20);

        $this->assertArrayHasKey('code.filepath', $span->getData());
    }

    public function testSqlOriginIsNotResolvedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.sql_origin' => false,
        ]);

        $span = $this->executeQueryAndRetrieveSpan('SELECT 1');

        $this->assertArrayNotHasKey('code.filepath', $span->getData());
    }

    public function testSqlOriginIsNotResolvedWhenUnderThreshold(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.sql_origin' => true,
            'sentry.tracing.sql_origin_threshold_ms' => 10,
        ]);

        $span = $this->executeQueryAndRetrieveSpan('SELECT 1', [], 5);

        $this->assertArrayNotHasKey('code.filepath', $span->getData());
    }

    private function executeQueryAndRetrieveSpan(string $query, array $bindings = [], int $time = 123): Span
    {
        $transaction = $this->startTransaction();

        $this->dispatchLaravelEvent(new QueryExecuted($query, $bindings, $time, DB::connection()));

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);

        return $spans[1];
    }
}
