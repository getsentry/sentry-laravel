<?php

namespace Sentry\Laravel\Tracing;

use Illuminate\Contracts\View\Engine;
use Illuminate\View\Factory;
use Sentry\SentrySdk;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Throwable;

final class ViewEngineDecorator implements Engine
{
    public const SHARED_KEY = '__sentry_tracing_view_name';

    /** @var Engine */
    private $engine;

    /** @var Factory */
    private $viewFactory;

    public function __construct(Engine $engine, Factory $viewFactory)
    {
        $this->engine = $engine;
        $this->viewFactory = $viewFactory;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string, mixed> $data
     */
    public function get($path, array $data = []): string
    {
        $parentSpan = SentrySdk::getCurrentHub()->getSpan();

        // If there is no sampled span there is no need to wrap the engine call
        if ($parentSpan === null || !$parentSpan->getSampled()) {
            return $this->engine->get($path, $data);
        }

        /** @var string $viewName */
        $viewName = $this->viewFactory->shared(self::SHARED_KEY, basename($path));

        $span = $parentSpan->startChild(
            SpanContext::make()
                ->setOp('view.render')
                ->setOrigin('auto.view')
                ->setDescription($viewName)
        );

        SentrySdk::getCurrentHub()->setSpan($span);

        try {
            return $this->engine->get($path, $data);
        } catch (Throwable $exception) {
            // Keep a status that was set explicitly while the view was rendering
            if ($span->getStatus() === null) {
                $span->setStatus(SpanStatus::internalError());
            }

            throw $exception;
        } finally {
            $span->finish();

            SentrySdk::getCurrentHub()->setSpan($parentSpan);
        }
    }

    /**
     * @param string       $name
     * @param array<mixed> $arguments
     *
     * @return mixed
     */
    public function __call($name, $arguments)
    {
        return $this->engine->{$name}(...$arguments);
    }
}
