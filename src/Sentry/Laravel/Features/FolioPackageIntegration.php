<?php

namespace Sentry\Laravel\Features;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Folio\Events\ViewMatched;
use Laravel\Folio\Folio;
use Laravel\Folio\MountPath;
use Laravel\Folio\Pipeline\MatchedView;
use Sentry\Breadcrumb;
use Sentry\Laravel\Integration;
use Sentry\Laravel\Tracing\Middleware;
use Sentry\SentrySdk;
use Sentry\Tracing\TransactionSource;

class FolioPackageIntegration extends Feature
{
    public function isApplicable(): bool
    {
        return class_exists(Folio::class);
    }

    public function onBoot(Dispatcher $events): void
    {
        $events->listen(ViewMatched::class, [$this, 'handleViewMatched']);
    }

    public function handleViewMatched(ViewMatched $matched): void
    {
        Middleware::signalRouteWasMatched();

        $routeName = $this->extractRouteForMatchedView($matched->matchedView, $matched->mountPath);
        $transactionName = Integration::formatHttpTransactionName($routeName, $this->resolveRequestMethod());

        Integration::addBreadcrumb(new Breadcrumb(
            Breadcrumb::LEVEL_INFO,
            Breadcrumb::TYPE_NAVIGATION,
            'folio.route',
            $transactionName
        ));

        Integration::setTransaction($transactionName);

        $transaction = SentrySdk::getIsolationScope()->getTransaction();

        if ($transaction === null || !$transaction->getSampled()) {
            return;
        }

        $transaction->setName($transactionName);
        $transaction->getMetadata()->setSource(TransactionSource::route());
        $transaction->setData([
            'http.route' => $routeName,
        ]);
    }

    private function resolveRequestMethod(): ?string
    {
        if (!$this->container()->bound('request')) {
            return null;
        }

        $request = $this->container()->make('request');

        if (!$request instanceof Request) {
            return null;
        }

        return $request->method();
    }

    private function extractRouteForMatchedView(MatchedView $matchedView, MountPath $mountPath): string
    {
        $path = Str::beforeLast('/' . ltrim($mountPath->baseUri . $matchedView->relativePath(), '/'), '.blade.php');

        return Str::replace(['[', ']'], ['{', '}'], $path);
    }
}
