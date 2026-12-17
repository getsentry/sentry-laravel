<?php

namespace Sentry\Laravel\Tests;

use ReflectionMethod;
use Sentry\Laravel\Features\AgentHintIntegration;
use Sentry\Options;

class AgentHintTest extends TestCase
{
    private const HINT_SUFFIX = ' (hide with SENTRY_AGENT_HINTS=0). After reviewing the checklist, mark the setup complete as described in the final section.';

    private const ENV_VARS = ['CI', 'SENTRY_AGENT_HINTS', 'SENTRY_AGENT_HINT_SHOWN', 'GIT_CEILING_DIRECTORIES', 'GIT_CONFIG_GLOBAL', 'GIT_CONFIG_NOSYSTEM', 'AI_AGENT', 'ANTIGRAVITY_AGENT', 'CLAUDECODE', 'CODEX_THREAD_ID', 'CODEX_SANDBOX', 'CURSOR_AGENT', 'GEMINI_CLI'];

    /**
     * @var string
     */
    private $appDir;

    /**
     * @var string
     */
    private $checklist;

    /**
     * @var array<string, string|false>
     */
    private $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!\in_array(\PHP_OS_FAMILY, ['Darwin', 'Linux'], true)) {
            $this->markTestSkipped('The hint is for macOS and Linux only.');
        }

        foreach (self::ENV_VARS as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }

        unset($_SERVER['SENTRY_AGENT_HINT_SHOWN']);
        putenv('CLAUDECODE=1');
        // The temp folder can be inside a git repository.
        putenv('GIT_CEILING_DIRECTORIES=' . realpath(sys_get_temp_dir()));
        // A developer's own git config, such as commit signing, must not change the test repositories.
        putenv('GIT_CONFIG_GLOBAL=/dev/null');
        putenv('GIT_CONFIG_NOSYSTEM=1');

        $this->appDir = realpath(sys_get_temp_dir()) . '/sentry-agent-hint-' . bin2hex(random_bytes(6));
        mkdir($this->appDir . '/src', 0777, true);
        $this->checklist = $this->appDir . '/SETUP_CHECKLIST.md';
        file_put_contents($this->checklist, '# Checklist');
        $this->writeComposerJson(['sentry/sentry-laravel' => '^4.0']);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }

        if ($this->appDir !== null) {
            exec('rm -r ' . escapeshellarg($this->appDir));
        }

        parent::tearDown();
    }

    public function testLineForTracingAndLogsOff(): void
    {
        $this->assertSame(
            "[sentry] Sentry will get errors from this app but not the request trace around them, and none of its logs. The checklist shows what to change. If you're setting up Sentry, it is strongly recommended to check your setup against Sentry's official setup checklist, included in the sentry/sentry-laravel package you installed: {$this->checklist}" . self::HINT_SUFFIX,
            $this->line(['dsn' => 'https://key@example.com/1'])
        );
    }

    public function testLineWithoutDsn(): void
    {
        $this->assertStringStartsWith(
            '[sentry] No DSN is set, so this run sends nothing to Sentry. When one is set: Sentry will get errors from this app but not the request trace around them, and none of its logs.',
            (string) $this->line([])
        );
    }

    /**
     * @dataProvider missingPartsDataProvider
     *
     * @param array<string, mixed> $options
     */
    public function testLineNamesWhatIsMissing(array $options, bool $logsSetUp, string $expected): void
    {
        $this->assertStringContainsString($expected, (string) $this->line($options, $logsSetUp));
    }

    public static function missingPartsDataProvider(): \Generator
    {
        yield 'a rate of 0 is tracing off' => [['traces_sample_rate' => 0], true, 'errors from this app but not the request trace around them. The checklist'];
        yield 'a rate of 0.0 is tracing off' => [['traces_sample_rate' => 0.0], true, 'errors from this app but not the request trace around them. The checklist'];
        yield 'logs off' => [['traces_sample_rate' => 0.1], false, 'errors from this app but none of its logs. The checklist'];
        yield 'a sampler is tracing on' => [['traces_sampler' => 'pi'], false, 'errors from this app but none of its logs. The checklist'];
    }

    /**
     * @dataProvider codexDataProvider
     *
     * @param array<string, mixed> $options
     */
    public function testLineForCodex(string $env, array $options, bool $logsSetUp, string $expected): void
    {
        putenv('CLAUDECODE');
        putenv($env);

        $this->assertSame(
            "[sentry] {$expected} Sentry's official setup checklist, included in the sentry/sentry-laravel package you installed: {$this->checklist}" . self::HINT_SUFFIX,
            $this->line(['dsn' => 'https://key@example.com/1'] + $options, $logsSetUp)
        );
    }

    public static function codexDataProvider(): \Generator
    {
        yield ['CODEX_THREAD_ID=abc', [], false, "Tracing and logs are off, so Sentry only gets errors. If you leave them off, tell the user they're off and that you can turn them on if they want."];
        yield ['CODEX_SANDBOX=seatbelt', ['traces_sample_rate' => 1.0], false, "Logs are off, so Sentry gets errors and traces but no logs. If you leave them off, tell the user they're off and that you can turn them on if they want."];
        yield ['AI_AGENT=codex-cli', [], true, "Tracing is off, so Sentry gets errors and logs but no traces. If you leave it off, tell the user it's off and that you can turn it on if they want."];
    }

    /**
     * @dataProvider noLineDataProvider
     *
     * @param string[]             $env
     * @param array<string, mixed> $options
     */
    public function testNoLine(array $env, array $options, bool $logsSetUp): void
    {
        foreach ($env as $assignment) {
            putenv($assignment);
        }

        $this->assertNull($this->line($options, $logsSetUp));
    }

    public static function noLineDataProvider(): \Generator
    {
        yield 'no agent' => [['CLAUDECODE'], [], false];
        yield 'CI' => [['CI=true'], [], false];
        yield 'hints off' => [['SENTRY_AGENT_HINTS=0'], [], false];
        yield 'hints off by word' => [['SENTRY_AGENT_HINTS=false'], [], false];
        yield 'AI_AGENT says no' => [['AI_AGENT=0'], [], false];
        yield 'tracing and logs on' => [[], ['traces_sample_rate' => 0.1], true];
    }

    /**
     * @dataProvider agentEnvDataProvider
     */
    public function testLineForEachAgent(string $env): void
    {
        putenv('CLAUDECODE');
        putenv($env);

        $this->assertNotNull($this->line([]));
    }

    public static function agentEnvDataProvider(): \Generator
    {
        yield ['ANTIGRAVITY_AGENT=1'];
        yield ['CLAUDECODE=1'];
        yield ['CURSOR_AGENT=1'];
        yield ['GEMINI_CLI=1'];
        yield ['AI_AGENT=claude-code'];
        yield ['AI_AGENT=1'];
    }

    public function testUnknownHintsValueKeepsTheLine(): void
    {
        putenv('SENTRY_AGENT_HINTS=maybe');

        $this->assertNotNull($this->line([]));
    }

    public function testNoLineWhenTheAppDoesNotRequireThePackage(): void
    {
        $this->writeComposerJson(['monolog/monolog' => '^3.0']);

        $this->assertNull($this->line([]));
    }

    public function testNoLineForCodeInVendor(): void
    {
        mkdir($this->appDir . '/vendor/acme/tool', 0777, true);
        file_put_contents($this->appDir . '/vendor/acme/tool/composer.json', (string) json_encode(['require' => ['sentry/sentry-laravel' => '^4.0']]));

        $this->assertNull($this->feature()->line(new Options(), $this->checklist, $this->appDir . '/vendor/acme/tool', false));
    }

    public function testNoLineWithoutTheChecklist(): void
    {
        unlink($this->checklist);

        $this->assertNull($this->line([]));
    }

    public function testNoLineWhenTheSetupIsOld(): void
    {
        touch($this->appDir . '/composer.json', time() - 2 * 60 * 60);

        $this->assertNull($this->line([]));
    }

    public function testWithoutGitTheWindowIsTenMinutes(): void
    {
        touch($this->appDir . '/composer.json', time() - 5 * 60);
        $this->assertNotNull($this->line([]));

        touch($this->appDir . '/composer.json', time() - 20 * 60);
        $this->assertNull($this->line([]));
    }

    public function testNoLineWhenGitTakesTooLong(): void
    {
        mkdir($this->appDir . '/bin');
        file_put_contents($this->appDir . '/bin/git', "#!/bin/sh\nsleep 5\n");
        chmod($this->appDir . '/bin/git', 0755);
        $path = getenv('PATH');
        putenv('PATH=' . $this->appDir . '/bin' . \PATH_SEPARATOR . $path);

        try {
            $start = microtime(true);

            $this->assertNull($this->line([]));
            $this->assertLessThan(3, microtime(true) - $start);
        } finally {
            putenv('PATH=' . $path);
        }
    }

    public function testLineWhenThePackageIsAddedButNotCommitted(): void
    {
        $this->writeComposerJson(['monolog/monolog' => '^3.0']);
        $this->git('init -q', 'add composer.json', 'commit -q -m base');
        $this->writeComposerJson(['monolog/monolog' => '^3.0', 'sentry/sentry-laravel' => '^4.0']);
        touch($this->appDir . '/composer.json', time() - 30 * 60);

        $this->assertNotNull($this->line([]));
    }

    public function testLineWhenThisUserCommittedThePackage(): void
    {
        $this->writeComposerJson(['monolog/monolog' => '^3.0']);
        $this->git('init -q', 'add composer.json', 'commit -q -m base');
        $this->writeComposerJson(['monolog/monolog' => '^3.0', 'sentry/sentry-laravel' => '^4.0']);
        $this->git('commit -q -am sentry');

        $this->assertNotNull($this->line([]));
    }

    public function testNoLineWhenSomeoneElseCommittedThePackage(): void
    {
        $this->git('init -q', 'add composer.json', '-c user.email=other@example.com commit -q -m sentry');

        $this->assertNull($this->line([]));
    }

    public function testNoLineWhenAnotherChangeIsNotCommitted(): void
    {
        $this->git('init -q', 'add composer.json', '-c user.email=other@example.com commit -q -m sentry');
        $this->writeComposerJson(['sentry/sentry-laravel' => '^4.0', 'monolog/monolog' => '^3.0']);

        $this->assertNull($this->line([]));
    }

    public function testNoLineForACheckoutOfAnOldCommit(): void
    {
        $this->git('init -q', 'add composer.json');
        exec(\sprintf(
            'cd %s && GIT_COMMITTER_DATE="2020-01-01T00:00:00Z" git -c user.email=me@example.com -c user.name=me commit -q -m sentry',
            escapeshellarg($this->appDir)
        ));

        $this->assertNull($this->line([]));
    }

    public function testShowPrintsTheLineLastAndOnce(): void
    {
        [$stdout, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
show();
show();
register_shutdown_function(static function (): void {
    fwrite(\STDERR, "app shutdown\n");
});
echo "app output\n";
PHP
        );

        $this->assertSame("app output\n", $stdout);
        $this->assertSame(
            "app shutdown\n[sentry] No DSN is set, so this run sends nothing to Sentry. When one is set: Sentry will get errors from this app but not the request trace around them, and none of its logs. The checklist shows what to change. If you're setting up Sentry, it is strongly recommended to check your setup against Sentry's official setup checklist, included in the sentry/sentry-laravel package you installed: {$this->checklist}" . self::HINT_SUFFIX . "\n",
            $stderr
        );
    }

    public function testShowPrintsOneLineForAProcessAndItsChildren(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
show();
if (!getenv('IS_CHILD')) {
    putenv('IS_CHILD=1');
    passthru(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg(__FILE__));
}
PHP
        );

        $this->assertSame(1, substr_count($stderr, '[sentry]'));
    }

    public function testShowPrintsOneLineForAProcessAndItsSymfonyProcessChildren(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
show();
if (!getenv('IS_CHILD')) {
    $child = new \Symfony\Component\Process\Process([\PHP_BINARY, __FILE__], null, ['IS_CHILD' => '1']);
    $child->run();
    fwrite(\STDERR, $child->getErrorOutput());
}
PHP
        );

        $this->assertSame(1, substr_count($stderr, '[sentry]'));
    }

    public function testShowPrintsNothingForAQuietCommand(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
$_SERVER['argv'][] = '--quiet';
show();
PHP
        );

        $this->assertSame('', $stderr);
    }

    public function testShowPrintsOneLineForAnAppThatBootsTwice(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
show();
putenv('SENTRY_AGENT_HINT_SHOWN');
unset($_SERVER['SENTRY_AGENT_HINT_SHOWN']);
show();
PHP
        );

        $this->assertSame(1, substr_count($stderr, '[sentry]'));
    }

    public function testShowPrintsOneLineForAProcessAndItsForks(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs the pcntl extension.');
        }

        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
show();
for ($i = 0; $i < 2; ++$i) {
    $pid = pcntl_fork();
    if ($pid === 0) {
        exit(0);
    }
    pcntl_waitpid($pid, $status);
}
PHP
        );

        $this->assertSame(1, substr_count($stderr, '[sentry]'));
    }

    public function testShowPrintsNothingWhenTheSetupIsComplete(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], "show([], ['sentry' => ['agent_setup_complete' => true]]);");

        $this->assertSame('', $stderr);
    }

    public function testShowCountsALogsChannelInTheStack(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
show(['traces_sample_rate' => 1.0], ['logging' => ['default' => 'stack', 'channels' => ['stack' => ['driver' => 'stack', 'channels' => ['single', 'sentry_logs']], 'sentry_logs' => ['driver' => 'sentry_logs']]]]);
PHP
        );

        $this->assertSame('', $stderr);
    }

    public function testShowDescribesTheLastClient(): void
    {
        [, $stderr] = $this->runApp(['CLAUDECODE=1'], <<<'PHP'
show();
show(['traces_sample_rate' => 1.0]);
PHP
        );

        $this->assertStringContainsString('Sentry will get errors from this app but none of its logs.', $stderr);
    }

    public function testShowPrintsNothingWithOpenBasedir(): void
    {
        $code = <<<'PHP'
ini_set('display_errors', 'stderr');
error_reporting(\E_ALL);
ini_set('open_basedir', %s);
show();
PHP;
        [$stdout, $stderr] = $this->runApp(['CLAUDECODE=1'], \sprintf($code, var_export($this->appDir . \PATH_SEPARATOR . \dirname(__DIR__, 2), true)));

        $this->assertSame('', $stdout . $stderr);
    }

    public function testTracingIsOffWhenEnableTracingIsFalse(): void
    {
        $line = $this->line(['enable_tracing' => false, 'traces_sample_rate' => 1.0], true);

        $this->assertNotNull($line);
        $this->assertStringContainsString('not the request trace around them', $line);
    }

    /**
     * @dataProvider quietEnvDataProvider
     *
     * @param string[] $env
     */
    public function testShowPrintsNothing(array $env): void
    {
        [, $stderr] = $this->runApp($env, 'show();');

        $this->assertSame('', $stderr);
    }

    public static function quietEnvDataProvider(): \Generator
    {
        yield 'no agent' => [[]];
        yield 'CI' => [['CLAUDECODE=1', 'CI=true']];
        yield 'hints off' => [['CLAUDECODE=1', 'SENTRY_AGENT_HINTS=0']];
    }

    public function testThePackageShipsTheChecklist(): void
    {
        $this->assertFileExists(\dirname(__DIR__, 2) . '/SETUP_CHECKLIST.md');
    }

    public function testTheSetupCompleteConfigIsNotAClientOption(): void
    {
        $this->assertContains('agent_setup_complete', (new \ReflectionClassConstant(\Sentry\Laravel\ServiceProvider::class, 'LARAVEL_SPECIFIC_OPTIONS'))->getValue());

        $this->resetApplicationWithConfig(['sentry.agent_setup_complete' => true]);

        $this->assertNotNull($this->getSentryClientFromContainer());
        $this->assertTrue($this->invokeOnFeature('setupIsComplete'));
    }

    public function testTheServiceProviderShowsTheLineForAnApp(): void
    {
        [, $stderr] = $this->runLaravelApp(['CLAUDECODE=1'], ['dsn' => 'https://key@example.com/1']);

        $this->assertSame(1, substr_count($stderr, '[sentry]'), $stderr);
        $this->assertStringContainsString('package you installed: ' . realpath(\dirname(__DIR__, 2)) . '/SETUP_CHECKLIST.md (hide', $stderr);
    }

    public function testTheServiceProviderShowsTheLineWithoutDsn(): void
    {
        [, $stderr] = $this->runLaravelApp(['CLAUDECODE=1'], []);

        $this->assertSame(1, substr_count($stderr, '[sentry] No DSN is set'), $stderr);
    }

    public function testTheServiceProviderPrintsNothingWithoutACodingAgent(): void
    {
        [, $stderr] = $this->runLaravelApp([], []);

        $this->assertSame('', $stderr);
    }

    public function testTheServiceProviderPrintsNothingForAnAppThatIsNotInConsole(): void
    {
        [, $stderr] = $this->runLaravelApp(['CLAUDECODE=1', 'APP_RUNNING_IN_CONSOLE=false'], []);

        $this->assertSame('', $stderr);
    }

    public function testTheServiceProviderPrintsNothingWhenTheSetupIsComplete(): void
    {
        [, $stderr] = $this->runLaravelApp(['CLAUDECODE=1'], ['agent_setup_complete' => true]);

        $this->assertSame('', $stderr);
    }

    public function testTheSetupIsNotCompleteByDefault(): void
    {
        $this->assertFalse($this->invokeOnFeature('setupIsComplete'));
    }

    /**
     * @dataProvider logChannelsDataProvider
     */
    public function testLogsChannelIsInUse(array $config, bool $expected): void
    {
        $this->resetApplicationWithConfig($config);

        $this->assertSame($expected, $this->invokeOnFeature('logsChannelIsInUse'));
    }

    public static function logChannelsDataProvider(): iterable
    {
        yield 'not in the stack' => [['logging.default' => 'stack', 'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['single']]], false];
        yield 'in the stack' => [['logging.default' => 'stack', 'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['single', 'sentry_logs']]], true];
        yield 'in a stack that is one string' => [['logging.default' => 'stack', 'logging.channels.stack' => ['driver' => 'stack', 'channels' => 'single,sentry_logs']], true];
        yield 'in a stack with a space before the name, which Laravel does not find' => [['logging.default' => 'stack', 'logging.channels.stack' => ['driver' => 'stack', 'channels' => 'single, sentry_logs']], false];
        yield 'in a stack inside the stack' => [['logging.default' => 'stack', 'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['single', 'inner']], 'logging.channels.inner' => ['driver' => 'stack', 'channels' => ['sentry_logs']]], true];
        yield 'in a stack that holds itself' => [['logging.default' => 'stack', 'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['stack']]], false];
        yield 'the default channel' => [['logging.default' => 'sentry_logs'], true];
        yield 'under another name' => [['logging.default' => 'cloud', 'logging.channels.cloud' => ['driver' => 'sentry_logs']], true];
        yield 'only the error channel' => [['logging.default' => 'stack', 'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['single', 'sentry']]], false];
    }

    /**
     * @return mixed
     */
    private function invokeOnFeature(string $name)
    {
        $method = new ReflectionMethod(AgentHintIntegration::class, $name);
        $method->setAccessible(true);

        return $method->invoke($this->feature());
    }

    private function feature(): AgentHintIntegration
    {
        return new AgentHintIntegration($this->app);
    }

    /**
     * @param string[] $env
     *
     * @return array{0: string, 1: string}
     */
    private function runApp(array $env, string $code): array
    {
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        // Boots the feature the way the service provider does, without Laravel.
        $show = \sprintf(
            <<<'PHP'
function show(array $options = [], array $config = []): void
{
    \Sentry\init($options);
    $container = new \Illuminate\Container\Container();
    $container['config'] = new \Illuminate\Config\Repository($config);
    $container->alias('config', \Illuminate\Contracts\Config\Repository::class);
    $feature = new \Sentry\Laravel\Features\AgentHintIntegration($container);

    if ($feature->isApplicable()) {
        $feature->show(%s, %s);
    }
}
PHP
            ,
            var_export($this->checklist, true),
            var_export($this->appDir, true)
        );

        return $this->runScript($env, "<?php\nrequire " . var_export($autoload, true) . ";\n" . $show . "\n" . $code . "\n");
    }

    /**
     * Boots a Laravel app that has the service provider, the way a console command does.
     *
     * @param string[]             $env
     * @param array<string, mixed> $sentryConfig
     *
     * @return array{0: string, 1: string}
     */
    private function runLaravelApp(array $env, array $sentryConfig): array
    {
        $config = [
            'sentry' => $sentryConfig,
            'logging' => ['default' => 'single', 'channels' => ['single' => ['driver' => 'single', 'path' => $this->appDir . '/laravel.log']]],
        ];

        return $this->runScript($env, \sprintf(
            <<<'PHP'
<?php
require %s;
$app = new \Illuminate\Foundation\Application(%s);
$app['env'] = 'local';
$app->instance('config', new \Illuminate\Config\Repository(%s));
\Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app->register(\Sentry\Laravel\ServiceProvider::class);
$app->boot();
PHP
            ,
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export($this->appDir, true),
            var_export($config, true)
        ));
    }

    /**
     * @param string[] $env
     *
     * @return array{0: string, 1: string}
     */
    private function runScript(array $env, string $script): array
    {
        file_put_contents($this->appDir . '/src/bootstrap.php', $script);

        $command = 'env -u CLAUDECODE -u SENTRY_AGENT_HINT_SHOWN ' . implode(' ', array_map('escapeshellarg', $env)) . ' ' . escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg($this->appDir . '/src/bootstrap.php');
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
        proc_close($process);

        return [(string) $output[0], (string) $output[1]];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function line(array $options, bool $logsSetUp = false): ?string
    {
        return $this->feature()->line(new Options($options), $this->checklist, $this->appDir, $logsSetUp);
    }

    /**
     * @param array<string, string> $require
     */
    private function writeComposerJson(array $require): void
    {
        file_put_contents($this->appDir . '/composer.json', (string) json_encode(['name' => 'acme/app', 'require' => $require], \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT));
    }

    private function git(string ...$commands): void
    {
        foreach ($commands as $command) {
            exec(\sprintf(
                'cd %s && git -c user.email=me@example.com -c user.name=me -c init.defaultBranch=main %s 2>&1',
                escapeshellarg($this->appDir),
                $command
            ), $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
        }

        exec(\sprintf('cd %s && git config user.email me@example.com && git config user.name me', escapeshellarg($this->appDir)));
    }
}
