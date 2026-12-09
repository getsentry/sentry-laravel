<?php

namespace Sentry\Laravel\Tests\Console;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use Sentry\Laravel\ServiceProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

class TestCommandTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ServiceProvider::class,
        ];
    }

    public function testSdkLogMessagesArePrintedToTheConsole(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);

        // Nothing listens on port 1, so sending the event fails fast and the SDK logs why
        Artisan::call('sentry:test', ['--dsn' => 'http://publickey@127.0.0.1:1/1'], $output);

        $this->assertStringContainsString('SDK(', $output->fetch());
    }
}
