<?php

namespace Sentry\Laravel\Tests\Tracing;

use Sentry\EventType;
use Sentry\Laravel\Tests\TestCase;

class RequestDataCollectionTest extends TestCase
{
    public function testRequestHeadersCookiesAndBodyAreFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
        ]);

        $data = $this->getTransactionDataForRequest('POST', [], [
            'theme' => 'dark',
            'laravel_session' => 'foo',
            'remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d' => 'bar',
        ], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer foo',
            'HTTP_X_REQUEST_ID' => 'bar',
            'HTTP_COOKIE' => 'theme=dark',
        ], '{"username":"jane","password":"secret"}');

        $this->assertSame('application/json', $data['http.request.header.content-type']);
        $this->assertSame('bar', $data['http.request.header.x-request-id']);
        $this->assertSame('[Filtered]', $data['http.request.header.authorization']);
        $this->assertSame([
            'theme=dark',
            'laravel_session=[Filtered]',
            'remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d=[Filtered]',
        ], $data['http.request.header.cookie']);
        $this->assertSame('{"username":"jane","password":"[Filtered]"}', $data['http.request.body.data']);
    }

    public function testFormRequestBodyIsFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
        ]);

        $data = $this->getTransactionDataForRequest('POST', [
            'username' => 'jane',
            'password' => 'secret',
        ]);

        $this->assertSame('{"username":"jane","password":"[Filtered]"}', $data['http.request.body.data']);
    }

    public function testRawRequestBodyIsReplaced(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
        ]);

        $data = $this->getTransactionDataForRequest('POST', [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'CONTENT_LENGTH' => '11',
        ], 'Hello World');

        $this->assertSame('[Filtered]', $data['http.request.body.data']);
    }

    public function testRequestBodyOverTheSizeLimitIsNotCollected(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.max_request_body_size' => 'small',
        ]);

        $content = json_encode(['data' => str_repeat('a', 1000)]);

        $data = $this->getTransactionDataForRequest('POST', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string) strlen($content),
        ], $content);

        $this->assertSame('application/json', $data['http.request.header.content-type']);
        $this->assertArrayNotHasKey('http.request.body.data', $data);
    }

    public function testRequestDataIsNotCollectedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.data_collection' => [
                'cookies' => ['mode' => 'off'],
                'http_headers' => [
                    'request' => ['mode' => 'off'],
                ],
                'http_bodies' => ['outgoingRequest', 'incomingResponse', 'outgoingResponse'],
            ],
        ]);

        $data = $this->getTransactionDataForRequest('POST', [], [
            'theme' => 'dark',
        ], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_REQUEST_ID' => 'bar',
        ], '{"username":"jane"}');

        $this->assertSame([], $this->getRequestDataKeys($data));
    }

    public function testHttpServerSpanRecordsUrlAttributes(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
        ]);

        $this->app['router']->get('/api/orders/{order}', static function () {
            return 'ok';
        });

        $this->get('http://shop.example:8080/api/orders/42?token=secret&page=2')->assertOk();

        $data = $this->getLastTransactionData();

        $this->assertSame('/api/orders/{order}', $data['http.route']);
        $this->assertSame('/api/orders/42', $data['url.path']);
        $this->assertSame('http://shop.example:8080/api/orders/42?token=[Filtered]&page=2', $data['url.full']);
        $this->assertSame('token=[Filtered]&page=2', $data['url.query']);
        $this->assertSame('http', $data['url.scheme']);
        $this->assertSame('shop.example', $data['server.address']);
        $this->assertSame(8080, $data['server.port']);
        $this->assertArrayNotHasKey('url', $data);
        $this->assertArrayNotHasKey('http.query', $data);
    }

    public function testHttpServerSpanKeepsQueryStringOrder(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
        ]);

        $this->app['router']->get('/search', static function () {
            return 'ok';
        });

        $this->get('https://shop.example/search?b=2&a=1')->assertOk();

        $data = $this->getLastTransactionData();

        $this->assertSame('https://shop.example/search?b=2&a=1', $data['url.full']);
        $this->assertSame('b=2&a=1', $data['url.query']);
        $this->assertSame('https', $data['url.scheme']);
        $this->assertSame(443, $data['server.port']);
    }

    public function testHttpServerSpanOmitsQueryWhenUrlQueryParamsAreOff(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.data_collection' => [
                'url_query_params' => ['mode' => 'off'],
            ],
        ]);

        $this->app['router']->get('/api/orders/{order}', static function () {
            return 'ok';
        });

        $this->get('http://shop.example/api/orders/42?page=2')->assertOk();

        $data = $this->getLastTransactionData();

        $this->assertSame('http://shop.example/api/orders/42', $data['url.full']);
        $this->assertArrayNotHasKey('url.query', $data);
    }

    public function testHttpServerSpanOmitsQueryWhenRequestHasNoQueryString(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
        ]);

        $this->app['router']->get('/', static function () {
            return 'ok';
        });

        $this->get('http://shop.example/')->assertOk();

        $data = $this->getLastTransactionData();

        $this->assertSame('/', $data['http.route']);
        $this->assertSame('/', $data['url.path']);
        $this->assertSame('http://shop.example/', $data['url.full']);
        $this->assertArrayNotHasKey('url.query', $data);
    }

    public function testHttpServerSpanOmitsHttpRouteForUnmatchedRoute(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.tracing.missing_routes' => true,
            'sentry.trace_ignore_status_codes' => [],
        ]);

        $this->get('http://shop.example/missing-page')->assertNotFound();

        $data = $this->getLastTransactionData();

        $this->assertArrayNotHasKey('http.route', $data);
        $this->assertSame('/missing-page', $data['url.path']);
        $this->assertSame('http://shop.example/missing-page', $data['url.full']);
        $this->assertSame('shop.example', $data['server.address']);
    }

    private function getLastTransactionData(): array
    {
        $transaction = $this->getLastSentryEvent();

        $this->assertNotNull($transaction);
        $this->assertSame(EventType::transaction(), $transaction->getType());

        return $transaction->getContexts()['trace']['data'];
    }

    private function getTransactionDataForRequest(string $method, array $parameters = [], array $cookies = [], array $server = [], ?string $content = null): array
    {
        $this->app['router']->any('/request', static function () {
            return 'ok';
        });

        $this->call($method, '/request', $parameters, $cookies, [], $server, $content)->assertOk();

        $transaction = $this->getLastSentryEvent();

        $this->assertNotNull($transaction);
        $this->assertSame(EventType::transaction(), $transaction->getType());

        return $transaction->getContexts()['trace']['data'];
    }

    /**
     * @return string[]
     */
    private function getRequestDataKeys(array $data): array
    {
        return array_values(array_filter(array_keys($data), static function (string $key): bool {
            return strpos($key, 'http.request.header.') === 0 || $key === 'http.request.body.data';
        }));
    }
}
