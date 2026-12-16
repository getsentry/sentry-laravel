<?php

namespace Sentry\Laravel;

use Illuminate\Support\ServiceProvider;

abstract class BaseServiceProvider extends ServiceProvider
{
    /**
     * Abstract type to bind Sentry as in the Service Container.
     *
     * @var string
     */
    public static $abstract = 'sentry';

    /**
     * Check if a DSN was set in the config.
     *
     * @return bool
     */
    protected function hasDsnSet(): bool
    {
        $config = $this->getUserConfig();

        return !empty($config['dsn']);
    }

    /**
     * Check if Spotlight was enabled in the config.
     *
     * @return bool
     */
    protected function hasSpotlightEnabled(): bool
    {
        if ($this->app->bound(Sentry::class)) {
            return $this->app->make(Sentry::class)->getClient()->getOptions()->isSpotlightEnabled();
        }

        $config = $this->getUserConfig();

        if (array_key_exists('spotlight', $config)) {
            $spotlight = $config['spotlight'];
        } else {
            $spotlight = $_SERVER['SENTRY_SPOTLIGHT'] ?? false;
        }

        if (empty($spotlight)) {
            return false;
        }

        if (\is_string($spotlight) && filter_var($spotlight, \FILTER_VALIDATE_URL) !== false) {
            return true;
        }

        return filter_var($spotlight, \FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Retrieve the user configuration.
     *
     * @return array
     */
    protected function getUserConfig(): array
    {
        $config = $this->app['config'][static::$abstract];

        return empty($config) ? [] : $config;
    }
}
