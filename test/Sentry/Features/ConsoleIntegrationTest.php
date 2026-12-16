<?php

namespace Sentry\Laravel\Tests\Features;

use Illuminate\Console\Events\CommandStarting;
use Sentry\Laravel\Tests\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

class ConsoleIntegrationTest extends TestCase
{
    public function testCommandBreadcrumbIsRecordedWhenEnabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => true,
        ]);

        $this->assertTrue($this->app['config']->get('sentry.breadcrumbs.command_info'));

        $this->dispatchCommandStartEvent();

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertEquals('Starting Artisan command: test:command', $lastBreadcrumb->getMessage());
        $this->assertEquals('--foo=bar', $lastBreadcrumb->getMetadata()['input']);
    }

    public function testCommandBreadcrumIsNotRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);

        $this->assertFalse($this->app['config']->get('sentry.breadcrumbs.command_info'));

        $this->dispatchCommandStartEvent();

        $this->assertEmpty($this->getCurrentSentryBreadcrumbs());
    }

    public function testCommandBreadcrumbFiltersSensitiveOptionAndArgumentValues(): void
    {
        $definition = new InputDefinition([
            new InputArgument('command', InputArgument::REQUIRED),
            new InputArgument('trigger', InputArgument::REQUIRED),
            new InputArgument('secret', InputArgument::OPTIONAL),
            new InputOption('account', null, InputOption::VALUE_REQUIRED),
            new InputOption('token', null, InputOption::VALUE_REQUIRED),
            new InputOption('password', 'p', InputOption::VALUE_REQUIRED),
            new InputOption('api-key', null, InputOption::VALUE_REQUIRED),
            new InputOption('tag', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
            new InputOption('no-interaction', 'n', InputOption::VALUE_NONE),
            new InputOption('unused-secret', null, InputOption::VALUE_REQUIRED),
        ]);

        $input = new ArgvInput([
            'artisan',
            'horse:groom',
            'status_line',
            'positional-secret',
            '--account=7',
            '--token=canary-command',
            '-p',
            'hunter2',
            '--api-key',
            'secret value',
            '--tag=a',
            '--tag=b',
            '--no-interaction',
        ], $definition);

        $this->dispatchLaravelEvent(
            new CommandStarting('horse:groom', $input, new BufferedOutput())
        );

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertSame(
            'horse:groom status_line [Filtered] --account=7 --token=[Filtered] --password=[Filtered] --api-key=[Filtered] --tag=a --tag=b --no-interaction',
            $lastBreadcrumb->getMetadata()['input']
        );
    }

    public function testCommandBreadcrumbFiltersArrayInput(): void
    {
        $definition = new InputDefinition([
            new InputArgument('command', InputArgument::REQUIRED),
            new InputOption('account', null, InputOption::VALUE_REQUIRED),
            new InputOption('token', null, InputOption::VALUE_REQUIRED),
        ]);

        $input = new ArrayInput([
            'command' => 'horse:groom',
            '--account' => '7',
            '--token' => 'canary-command',
        ], $definition);

        $this->dispatchLaravelEvent(
            new CommandStarting('horse:groom', $input, new BufferedOutput())
        );

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertSame(
            'horse:groom --account=7 --token=[Filtered]',
            $lastBreadcrumb->getMetadata()['input']
        );
    }

    public function testCommandBreadcrumbDoesNotExposeUnboundInput(): void
    {
        $this->dispatchLaravelEvent(
            new CommandStarting(
                'horse:groom',
                new ArgvInput(['artisan', 'horse:groom', '--token=secret']),
                new BufferedOutput()
            )
        );

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertSame('', $lastBreadcrumb->getMetadata()['input']);
    }

    private function dispatchCommandStartEvent(): void
    {
        $definition = new InputDefinition([
            new InputOption('foo', null, InputOption::VALUE_REQUIRED),
        ]);

        $this->dispatchLaravelEvent(
            new CommandStarting(
                'test:command',
                new ArgvInput(['artisan', '--foo=bar'], $definition),
                new BufferedOutput()
            )
        );
    }
}
