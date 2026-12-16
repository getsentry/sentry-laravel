<?php

namespace Sentry\Laravel\Tracing;

use Closure;
use Illuminate\Http\Request;
use Laravel\Lumen\Application as LumenApplication;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpSpanDataCollector;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\Laravel\Http\LaravelRequestFetcher;
use Sentry\Laravel\Http\SensitiveCookieFilter;
use Sentry\Laravel\Integration;
use Sentry\Laravel\Sentry;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\TransactionSource;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

use function Sentry\continueTrace;
use function Sentry\startTransaction;

/**
 * @internal
 */
class Middleware
{
    /**
     * The current active transaction.
     *
     * @var \Sentry\Tracing\Transaction|null
     */
    protected $transaction;

    /**
     * The span for the `app.handle` part of the application.
     *
     * @var \Sentry\Tracing\Span|null
     */
    protected $appSpan;

    /**
     * The timestamp of application bootstrap completion.
     *
     * @var float|null
     */
    private $bootedTimestamp;

    /**
     * Whether we should continue tracing after the response has been sent to the client.
     *
     * @var bool
     */
    private $continueAfterResponse;

    /**
     * Whether a defined route was matched in the application.
     *
     * @var bool
     */
    private $didRouteMatch = false;

    /**
     * Construct the Sentry tracing middleware.
     */
    public function __construct(bool $continueAfterResponse = true)
    {
        $this->continueAfterResponse = $continueAfterResponse;
    }

    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        if (app()->bound(Sentry::class)) {
            $this->startTransaction($request);
        }

        return $next($request);
    }

    /**
     * Handle the application termination.
     *
     * @param \Illuminate\Http\Request $request
     * @param mixed $response
     *
     * @return void
     */
    public function terminate(Request $request, $response): void
    {
        // If there is no transaction there is nothing for us to do
        if ($this->transaction === null) {
            return;
        }

        if ($this->shouldRouteBeIgnored($request)) {
            $this->discardTransaction();

            return;
        }

        if ($this->appSpan !== null) {
            $this->appSpan->finish();
            $this->appSpan = null;
        }

        $this->transaction->setData($this->collectRequestData());

        /** @var mixed $route Lumen returns the route data as an array */
        $route = $request->route();

        // Lumen does not dispatch the `RouteMatched` event, so the route is taken from the request
        if ($this->isLumen() && is_array($route)) {
            [$routeName] = Integration::extractNameAndSourceForLumenRoute($route, $request->path());

            $this->transaction->setData([
                'http.route' => $routeName,
            ]);
        }

        if ($response instanceof SymfonyResponse) {
            $this->hydrateResponseData($response);
        }

        if ($this->continueAfterResponse) {
            // Resolving the transaction finisher class will register the terminating callback
            // which is responsible for calling `finishTransaction`. We have registered the
            // class as a singleton to keep the state in the container and away from here
            // this way we ensure the callback is only registered once even for Octane.
            app(TransactionFinisher::class);
        } else {
            $this->finishTransaction();
        }
    }

    /**
     * Set the timestamp of application bootstrap completion.
     *
     * @param float|null $timestamp The unix timestamp of the booted event, default to `microtime(true)` if not `null`.
     *
     * @return void
     *
     * @internal This method should only be invoked right after the application has finished "booting".
     */
    public function setBootedTimestamp(?float $timestamp = null): void
    {
        $this->bootedTimestamp = $timestamp ?? microtime(true);
    }

    private function startTransaction(Request $request): void
    {
        $scope = SentrySdk::getIsolationScope();
        $client = SentrySdk::getClient();

        // Prevent starting a new transaction if we are already in a transaction
        if ($scope->getTransaction() !== null) {
            return;
        }

        // Reset our internal state in case we are handling multiple requests (e.g. in Octane)
        $this->didRouteMatch = false;

        // Try $_SERVER['REQUEST_TIME_FLOAT'] then LARAVEL_START and fallback to microtime(true) if neither are defined
        $requestStartTime = $request->server(
            'REQUEST_TIME_FLOAT',
            defined('LARAVEL_START')
                ? LARAVEL_START
                : microtime(true)
        );

        $context = continueTrace(
            $request->header('sentry-trace', ''),
            $request->header('baggage', '')
        );

        // OTLP external propagation relies on the scope not already carrying a Sentry span,
        // but continueTrace() still needs to run so incoming distributed trace headers can
        // populate the scope propagation context while tracing is disabled.
        if (!$client->getOptions()->isTracingEnabled()) {
            return;
        }

        $requestMethod = strtoupper($request->method());
        $requestPath = '/' . ltrim($request->path(), '/');

        $context->setOp('http.server');
        $context->setName(Integration::formatHttpTransactionName($requestPath, $requestMethod));
        $context->setOrigin('auto.http.server');
        $context->setSource(TransactionSource::url());
        $context->setStartTimestamp($requestStartTime);

        $context->setData(array_merge([
            'url.path' => $requestPath,
            'http.request.method' => $requestMethod,
        ], $this->collectUrlData($request)));

        $transaction = startTransaction($context);

        $scope->setSpan($transaction);

        // If this transaction is not sampled, we can stop here to prevent doing work for nothing
        if (!$transaction->getSampled()) {
            return;
        }

        $this->transaction = $transaction;

        $bootstrapSpan = $this->addAppBootstrapSpan();

        $this->appSpan = $this->transaction->startChild(
            SpanContext::make()
                ->setOp('middleware.handle')
                ->setOrigin('auto.http.server')
                ->setStartTimestamp($bootstrapSpan ? $bootstrapSpan->getEndTimestamp() : microtime(true))
        );

        $scope->setSpan($this->appSpan);
    }

    private function discardTransaction(): void
    {
        $this->appSpan = null;
        $this->transaction = null;
        $this->didRouteMatch = false;
        $this->bootedTimestamp = null;

        SentrySdk::getIsolationScope()->setSpan(null);
    }

    private function addAppBootstrapSpan(): ?Span
    {
        if ($this->bootedTimestamp === null) {
            return null;
        }

        $bootedTimestamp = $this->bootedTimestamp;

        // Consume the booted timestamp, because we don't want to report the boot(strap) spans more than once
        $this->bootedTimestamp = null;

        // In long-running workers (e.g. Octane) the application boots before the request starts, so there is no
        // bootstrap time to report. The span would end before it starts, which makes Sentry drop the transaction.
        if ($bootedTimestamp < $this->transaction->getStartTimestamp()) {
            return null;
        }

        $span = $this->transaction->startChild(
            SpanContext::make()
                ->setOp('app.bootstrap')
                ->setOrigin('auto.http.server')
                ->setStartTimestamp($this->transaction->getStartTimestamp())
                ->setEndTimestamp($bootedTimestamp)
        );

        // Add more information about the bootstrap section if possible
        $this->addBootDetailTimeSpans($span);

        return $span;
    }

    private function addBootDetailTimeSpans(Span $bootstrap): void
    {
        // This constant should be defined right after the composer `autoload.php` require statement in `public/index.php`
        // define('SENTRY_AUTOLOAD', microtime(true));
        if (!defined('SENTRY_AUTOLOAD') || !SENTRY_AUTOLOAD) {
            return;
        }

        $bootstrap->startChild(
            SpanContext::make()
                ->setOp('app.php.autoload')
                ->setOrigin('auto.http.server')
                ->setStartTimestamp($this->transaction->getStartTimestamp())
                ->setEndTimestamp(SENTRY_AUTOLOAD)
        );
    }

    /**
     * @return array<string, string|int>
     */
    private function collectUrlData(Request $request): array
    {
        $options = SentrySdk::getClient()->getOptions();
        $data = [
            'url.scheme' => $request->getScheme(),
        ];

        $host = $request->getHost();
        if ($host !== '') {
            $data['server.address'] = $host;
        }

        $port = $request->getPort();
        if (is_numeric($port)) {
            $data['server.port'] = (int) $port;
        }

        // Built from the request URI to keep the query string as it was sent, `fullUrl()` normalizes it
        $url = $request->getSchemeAndHttpHost() . $request->getRequestUri();

        $fullUrl = HttpUrlCollector::collect($options, $url);
        if ($fullUrl !== null) {
            $data['url.full'] = $fullUrl;
        }

        $query = HttpUrlCollector::collectQueryString($options, (string) parse_url($url, PHP_URL_QUERY));
        if ($query !== null) {
            $data['url.query'] = $query;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function collectRequestData(): array
    {
        $request = (new LaravelRequestFetcher)->fetchRequest();
        if ($request === null) {
            return [];
        }

        return HttpSpanDataCollector::collectServerRequest(SentrySdk::getClient()->getOptions(), $request);
    }

    private function hydrateResponseData(SymfonyResponse $response): void
    {
        $this->transaction->setHttpStatus($response->getStatusCode());
        $this->transaction->setData([
            'http.response.status_code' => $response->getStatusCode(),
        ]);

        $this->transaction->setData($this->collectResponseData($response));
    }

    /**
     * @return array<string, mixed>
     */
    private function collectResponseData(SymfonyResponse $response): array
    {
        $options = SentrySdk::getClient()->getOptions();
        $type = HttpMessageType::outgoingResponse();

        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[] = [$cookie->getName(), SensitiveCookieFilter::filterValue($cookie->getName(), $cookie->getValue())];
        }

        // Streamed and file responses have no content (`false`), which the collector skips
        return HttpSpanDataCollector::collectHeaders($options, $type, $response->headers->all())
            + HttpSpanDataCollector::collectCookiePairs($options, $type, $cookies)
            + HttpSpanDataCollector::collectBody($options, $type, $response->getContent(), (string) $response->headers->get('Content-Type', ''));
    }

    public function finishTransaction(): void
    {
        // We could end up multiple times here since we register a terminating callback so
        // double check if we have a transaction before trying to finish it since it could
        // have already been finished in between being registered and being executed again
        if ($this->transaction === null) {
            return;
        }

        // Make sure we set the transaction and not have a child span in the Sentry SDK
        // If the transaction is not on the scope during finish, the trace.context is wrong
        SentrySdk::getIsolationScope()->setSpan($this->transaction);

        $this->transaction->finish();
        $this->transaction = null;
    }

    private function internalSignalRouteWasMatched(): void
    {
        $this->didRouteMatch = true;
    }

    /**
     * Indicates if the route should be ignored and the transaction discarded.
     */
    private function shouldRouteBeIgnored(Request $request): bool
    {
        // Laravel Lumen doesn't use `illuminate/routing`.
        // Instead we use the route available on the request to detect if a route was matched.
        if ($this->isLumen()) {
            return $request->route() === null && config('sentry.tracing.missing_routes', false) === false;
        }

        // If a route has not been matched we ignore unless we are configured to trace missing routes
        return !$this->didRouteMatch && config('sentry.tracing.missing_routes', false) === false;
    }

    private function isLumen(): bool
    {
        return app() instanceof LumenApplication;
    }

    public static function signalRouteWasMatched(): void
    {
        if (!app()->bound(self::class)) {
            return;
        }

        app(self::class)->internalSignalRouteWasMatched();
    }
}
