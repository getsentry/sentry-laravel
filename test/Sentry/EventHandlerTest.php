<?php

namespace Sentry\Laravel\Tests;

use Illuminate\Database\Events\QueryExecuted;
use ReflectionClass;
use RuntimeException;
use Sentry\Laravel\EventHandler;
use Orchestra\Testbench\TestCase;

class EventHandlerTest extends TestCase
{
    public function testMissingEventHandlerThrowsException(): void
    {
        $handler = new EventHandler($this->app, []);

        $this->expectException(RuntimeException::class);

        /** @noinspection PhpUndefinedMethodInspection */
        $handler->thisIsNotAHandlerAndShouldThrowAnException();
    }

    public function testAllMappedEventHandlersExist(): void
    {
        $this->tryAllEventHandlerMethods(
            $this->getEventHandlerMapFromEventHandler('eventHandlerMap')
        );
    }

    public function testAllMappedAuthEventHandlersExist(): void
    {
        $this->tryAllEventHandlerMethods(
            $this->getEventHandlerMapFromEventHandler('authEventHandlerMap')
        );
    }

    public function testAllMappedOctaneEventHandlersExist(): void
    {
        $this->tryAllEventHandlerMethods(
            $this->getEventHandlerMapFromEventHandler('octaneEventHandlerMap')
        );
    }

    public function testFlatBreadcrumbConfigKeysAreIgnored(): void
    {
        $handler = new EventHandler($this->app, [
            'breadcrumbs.sql_queries' => false,
            'breadcrumbs.logs' => false,
            'breadcrumbs.octane_tick_info' => false,
            'breadcrumbs.octane_task_info' => false,
        ]);

        $events = $this->app['events'];
        $handler->subscribe($events);

        $this->assertTrue($events->hasListeners(QueryExecuted::class));

        $reflection = new ReflectionClass($handler);

        foreach (['recordSqlQueries', 'recordLaravelLogs', 'recordOctaneTickInfo', 'recordOctaneTaskInfo'] as $propertyName) {
            $property = $reflection->getProperty($propertyName);
            $property->setAccessible(true);

            $this->assertTrue($property->getValue($handler));
        }
    }

    private function tryAllEventHandlerMethods(array $methods): void
    {
        $handler = new EventHandler($this->app, []);

        $methods = array_map(static function ($method) {
            return "{$method}Handler";
        }, array_unique(array_values($methods)));

        foreach ($methods as $handlerMethod) {
            $this->assertTrue(method_exists($handler, $handlerMethod));
        }
    }

    private function getEventHandlerMapFromEventHandler($eventHandlerMapName)
    {
        $class = new ReflectionClass(EventHandler::class);

        $attributes = $class->getStaticProperties();

        return $attributes[$eventHandlerMapName];
    }
}
