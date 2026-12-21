<?php

namespace Sentry\Laravel\Tests;

class BoostGuidelineTest extends TestCase
{
    /**
     * Laravel Boost discovers third-party guidelines from installed
     * packages by convention, at resources/boost/guidelines/core.blade.php,
     * with no registration needed. Guard that the file ships there and
     * keeps covering the setup points agents most often get wrong.
     */
    public function testBoostGuidelineShipsAtTheDiscoveredPath(): void
    {
        $path = \dirname(__DIR__, 2) . '/resources/boost/guidelines/core.blade.php';

        $this->assertFileExists($path);

        $guideline = (string) file_get_contents($path);

        $this->assertStringContainsString('SENTRY_LARAVEL_DSN', $guideline);
        $this->assertStringContainsString('traces_sample_rate', $guideline);
        $this->assertStringContainsString("driver => 'sentry_logs'", $guideline);
        $this->assertStringContainsString('sentry:test', $guideline);
        $this->assertStringContainsString('agent_setup_complete', $guideline);
    }
}
