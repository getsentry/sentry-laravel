<?php

namespace Sentry\Laravel\Features;

use Illuminate\Contracts\Config\Repository;
use Sentry\Options;
use Sentry\SentrySdk;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Points a coding agent that is setting up Sentry at the setup checklist, at the end of a console command.
 *
 * @internal
 */
class AgentHintIntegration extends Feature
{
    private const PACKAGE = 'sentry/sentry-laravel';

    private const CODING_AGENT_ENV_VARS = ['ANTIGRAVITY_AGENT', 'CLAUDECODE', 'CODEX_THREAD_ID', 'CODEX_SANDBOX', 'CURSOR_AGENT', 'GEMINI_CLI'];

    private const FALSY_ENV_VALUES = ['false', 'f', 'n', 'no', 'off', '0'];

    private const TRUTHY_ENV_VALUES = ['true', 't', 'y', 'yes', 'on', '1'];

    private const SETUP_IN_PROGRESS_SECONDS = 60 * 60;

    // Without git we can't tell whose change it is, so the window is shorter.
    private const SETUP_IN_PROGRESS_SECONDS_WITHOUT_GIT = 10 * 60;

    // For all of the git calls of one hint together.
    private const GIT_TIMEOUT_SECONDS = 1.0;

    private const HINT_OWNED_ENV_VAR = 'SENTRY_AGENT_HINT_SHOWN';

    private const NO_DSN_NOTE = 'No DSN is set, so this run sends nothing to Sentry. When one is set:';

    /**
     * @var bool An app can boot more than once in a process, and the agent should get one line.
     */
    private static $registered = false;

    /**
     * @var float
     */
    private $gitDeadline = 0.0;

    public function isApplicable(): bool
    {
        $app = $this->container();

        return \in_array(\PHP_SAPI, ['cli', 'phpdbg'], true)
            // Octane's workers serve requests from the cli SAPI.
            && (!method_exists($app, 'runningInConsole') || $app->runningInConsole())
            && \in_array(\PHP_OS_FAMILY, ['Darwin', 'Linux'], true)
            && !$this->setupIsComplete()
            && $this->runningUnderCodingAgent()
            && !getenv(self::HINT_OWNED_ENV_VAR)
            && !$this->commandIsQuiet()
            // PHPUnit fails a test that runs in its own process and writes to stderr.
            && !(method_exists($app, 'runningUnitTests') && $app->runningUnitTests())
            // Looking for the app's composer.json outside the allowed paths would raise warnings.
            && !\ini_get('open_basedir');
    }

    private function commandIsQuiet(): bool
    {
        foreach ((array) ($_SERVER['argv'] ?? []) as $argument) {
            if (\in_array($argument, ['-q', '--quiet', '--silent'], true)) {
                return true;
            }
        }

        return false;
    }

    public function onBoot(): void
    {
        $app = $this->container();

        $this->show(\dirname(__DIR__, 4) . '/SETUP_CHECKLIST.md', method_exists($app, 'basePath') ? $app->basePath() : '');
    }

    public function onBootInactive(): void
    {
        $this->onBoot();
    }

    /**
     * Writes the hint as the last thing of this process, if there is one to show by then.
     *
     * @param string $checklist The path of this package's SETUP_CHECKLIST.md
     * @param string $appPath   The folder of the app
     */
    public function show(string $checklist, string $appPath): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;
        $pid = getmypid();

        // For child processes, such as the commands that `schedule:run` starts.
        if (\function_exists('putenv')) {
            @putenv(self::HINT_OWNED_ENV_VAR . '=1');
        }

        // Symfony Process only passes on the variables that are also in $_SERVER.
        $_SERVER[self::HINT_OWNED_ENV_VAR] = '1';

        $write = function () use ($checklist, $appPath, $pid): void {
            try {
                $client = SentrySdk::getCurrentHub()->getClient();

                // A forked worker has this function too, and the agent should get one line.
                if ($client === null || getmypid() !== $pid) {
                    return;
                }

                $line = $this->line($client->getOptions(), $checklist, $appPath, $this->logsChannelIsInUse());

                if ($line === null) {
                    return;
                }

                // Not `STDERR`: a test runner's output filter on that stream would swallow the line.
                $stderr = @fopen('php://stderr', 'w');

                if ($stderr !== false) {
                    fwrite($stderr, $line . \PHP_EOL);
                    fclose($stderr);
                }
            } catch (\Throwable $e) {
                // The hint must never break the app.
            }
        };

        // Agents often cut a command's output with `| tail`, so the hint goes last: a function
        // that is registered during shutdown runs after the ones the app registered.
        register_shutdown_function(static function () use ($write): void {
            register_shutdown_function($write);
        });
    }

    /**
     * The line for a coding agent that is setting up Sentry in the app at `$appPath`, if there is one to show.
     */
    public function line(Options $options, string $checklist, string $appPath, bool $logsSetUp): ?string
    {
        if (!$this->runningUnderCodingAgent()) {
            return null;
        }

        $rate = $options->getTracesSampleRate();
        $tracingOn = $options->isTracingEnabled() && ($options->getTracesSampler() !== null || ($rate !== null && $rate > 0));

        if ($tracingOn && $logsSetUp) {
            return null;
        }

        $composerJson = $this->appComposerJson($appPath);

        if ($composerJson === null || !is_file($checklist)) {
            return null;
        }

        // The git calls come last, so a complete setup never pays for them.
        if (!$this->setupInProgress($composerJson)) {
            return null;
        }

        $hint = $this->hintText($tracingOn, $logsSetUp, $checklist);

        if ($options->getDsn() === null) {
            $hint = self::NO_DSN_NOTE . ' ' . $hint;
        }

        return \sprintf(
            '[sentry] %s (hide with SENTRY_AGENT_HINTS=0). After reviewing the checklist, mark the setup complete as described in the final section.',
            $hint
        );
    }

    private function runningUnderCodingAgent(): bool
    {
        if ($this->envToBool(getenv('CI')) === true || $this->envToBool(getenv('SENTRY_AGENT_HINTS'), true) === false) {
            return false;
        }

        $aiAgent = getenv('AI_AGENT');

        if ($aiAgent !== false && $aiAgent !== '') {
            return $this->envToBool($aiAgent, true) !== false;
        }

        foreach (self::CODING_AGENT_ENV_VARS as $name) {
            $value = getenv($name);

            if ($value !== false && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string|false $value
     */
    private function envToBool($value, bool $strict = false): ?bool
    {
        if ($value === false) {
            return $strict ? null : false;
        }

        $normalized = strtolower(trim($value));

        if (\in_array($normalized, self::FALSY_ENV_VALUES, true)) {
            return false;
        }

        if (\in_array($normalized, self::TRUTHY_ENV_VALUES, true)) {
            return true;
        }

        return $strict ? null : $normalized !== '';
    }

    private function hintText(bool $tracingOn, bool $logsOn, string $checklist): string
    {
        $codex = stripos((string) getenv('AI_AGENT'), 'codex') !== false || getenv('CODEX_THREAD_ID') || getenv('CODEX_SANDBOX');

        if ($codex) {
            if ($tracingOn) {
                $off = "Logs are off, so Sentry gets errors and traces but no logs. If you leave them off, tell the user they're off and that you can turn them on if they want.";
            } elseif ($logsOn) {
                $off = "Tracing is off, so Sentry gets errors and logs but no traces. If you leave it off, tell the user it's off and that you can turn it on if they want.";
            } else {
                $off = "Tracing and logs are off, so Sentry only gets errors. If you leave them off, tell the user they're off and that you can turn them on if they want.";
            }

            return \sprintf("%s Sentry's official setup checklist, included in the %s package you installed: %s", $off, self::PACKAGE, $checklist);
        }

        if ($tracingOn) {
            $missing = 'Sentry will get errors from this app but none of its logs.';
        } elseif ($logsOn) {
            $missing = 'Sentry will get errors from this app but not the request trace around them.';
        } else {
            $missing = 'Sentry will get errors from this app but not the request trace around them, and none of its logs.';
        }

        return \sprintf(
            "%s The checklist shows what to change. If you're setting up Sentry, it is strongly recommended to check your setup against Sentry's official setup checklist, included in the %s package you installed: %s",
            $missing,
            self::PACKAGE,
            $checklist
        );
    }

    /**
     * The nearest composer.json that requires the package, unless the app itself is an installed dependency.
     */
    private function appComposerJson(string $appPath): ?string
    {
        $dir = $appPath === '' ? false : realpath(is_dir($appPath) ? $appPath : \dirname($appPath));

        if ($dir === false || strpos($dir . \DIRECTORY_SEPARATOR, \DIRECTORY_SEPARATOR . 'vendor' . \DIRECTORY_SEPARATOR) !== false) {
            return null;
        }

        for ($i = 0; $i < 25; ++$i) {
            $candidate = $dir . \DIRECTORY_SEPARATOR . 'composer.json';

            if (is_file($candidate) && is_readable($candidate) && $this->requiresPackage((string) file_get_contents($candidate))) {
                return $candidate;
            }

            $parent = \dirname($dir);

            if ($parent === $dir) {
                return null;
            }

            $dir = $parent;
        }

        return null;
    }

    private function requiresPackage(string $composerJson): bool
    {
        $manifest = json_decode($composerJson, true);

        if (!\is_array($manifest)) {
            return false;
        }

        foreach (['require', 'require-dev'] as $section) {
            if (\is_array($manifest[$section] ?? null) && isset($manifest[$section][self::PACKAGE])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this user added the package to the app's composer.json a short time ago.
     */
    private function setupInProgress(string $composerJson): bool
    {
        $now = microtime(true);
        $this->gitDeadline = $now + self::GIT_TIMEOUT_SECONDS;
        $changed = filemtime($composerJson);

        if ($changed === false || $changed < $now - self::SETUP_IN_PROGRESS_SECONDS) {
            return false;
        }

        $cwd = \dirname($composerJson);
        $status = $this->git($cwd, ['status', '--porcelain', '--', 'composer.json']);

        if ($status === false) {
            return false;
        }

        if ($status === null) {
            return $changed >= $now - self::SETUP_IN_PROGRESS_SECONDS_WITHOUT_GIT;
        }

        if (strpos($status, '??') === 0) {
            return true;
        }

        if ($status !== '') {
            $committed = $this->git($cwd, ['show', 'HEAD:./composer.json']);

            if ($committed === false) {
                return false;
            }

            if (!$this->requiresPackage((string) $committed)) {
                return true;
            }
        }

        // A checkout also gives a clean file a new mtime, so only count a commit that was made here.
        // The file lists the package, so a commit that changed how often its name is there added it.
        $committer = $this->git($cwd, [
            'log',
            '-1',
            '--since=' . (int) ($now - self::SETUP_IN_PROGRESS_SECONDS),
            '-S"' . self::PACKAGE . '"',
            '--format=%ce',
            '--',
            'composer.json',
        ]);

        return \is_string($committer) && $committer !== '' && $committer === $this->git($cwd, ['config', 'user.email']);
    }

    /**
     * A git command's output, null when git has no answer, or false when it took too long.
     *
     * @param string[] $args
     *
     * @return string|false|null
     */
    private function git(string $cwd, array $args)
    {
        $remaining = $this->gitDeadline - microtime(true);

        if ($remaining <= 0) {
            return false;
        }

        // The Laravel console requires symfony/process, this package doesn't.
        if ($cwd === '' || !class_exists(Process::class)) {
            return null;
        }

        try {
            // Read only: don't take the index lock or run a configured fsmonitor command.
            $process = new Process(array_merge(['git', '--no-optional-locks', '-c', 'core.fsmonitor=false'], $args), $cwd);
            $process->setTimeout($remaining);
            $process->run();

            return $process->isSuccessful() ? trim($process->getOutput()) : null;
        } catch (ProcessTimedOutException $e) {
            return false;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function setupIsComplete(): bool
    {
        return ($this->getUserConfig()['agent_setup_complete'] ?? false) === true;
    }

    /**
     * Whether the default log channel is, or stacks, a channel that sends logs to Sentry.
     */
    private function logsChannelIsInUse(): bool
    {
        $config = $this->container()->make(Repository::class);
        $channels = $config->get('logging.channels', []);
        $default = $config->get('logging.default');

        if (!\is_array($channels) || !\is_string($default)) {
            return false;
        }

        return $this->channelSendsLogs($channels, $default, 5);
    }

    /**
     * @param array<array-key, mixed> $channels
     */
    private function channelSendsLogs(array $channels, string $name, int $depth): bool
    {
        // Laravel doesn't trim the names either: a name with a space finds no channel.
        $channel = $channels[$name] ?? null;

        if (!\is_array($channel) || $depth === 0) {
            return false;
        }

        if (($channel['driver'] ?? null) === 'sentry_logs') {
            return true;
        }

        if (($channel['driver'] ?? null) !== 'stack') {
            return false;
        }

        $stacked = $channel['channels'] ?? [];

        foreach (\is_string($stacked) ? explode(',', $stacked) : (\is_array($stacked) ? $stacked : []) as $stackedName) {
            if (\is_string($stackedName) && $this->channelSendsLogs($channels, $stackedName, $depth - 1)) {
                return true;
            }
        }

        return false;
    }
}
