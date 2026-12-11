<?php

namespace digitaldiff\diffbase\controllers;

use Craft;
use craft\queue\Queue;
use craft\queue\QueueInterface;
use craft\web\Controller;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;
use yii\web\Response;

class UpdateController extends Controller
{
    protected array|bool|int $allowAnonymous = ['composer-update', 'craft-update', 'queue-run'];
    public $enableCsrfValidation = false;

    public function actionComposerUpdate(): Response
    {
        Craft::$app->getResponse()->getHeaders()->set('Access-Control-Allow-Origin', 'https://smart.diff.ch');

        $plugin = Craft::$app->getPlugins()->getPlugin('diffbase');
        $settings = $plugin->getSettings();

        $providedKey = Craft::$app->getRequest()->getParam('key') ??
            Craft::$app->getRequest()->getHeaders()->get('X-API-Key');

        if (!$providedKey || $providedKey !== $settings->apiKey) {
            Craft::$app->getResponse()->setStatusCode(401);
            return $this->asJson(['error' => 'Invalid API key']);
        }

        set_time_limit(300);

        // exec()/shell_exec() sind auf Managed-/Shared-Hosting oft deaktiviert; proc_open() (das
        // Symfony\Process nutzt) ist häufig noch aktiv, u.a. weil Craft es selbst für den
        // Sendmail-Mailversand (Symfony\Component\Mailer\...\ProcessStream) benötigt.
        if (!function_exists('proc_open')) {
            return $this->asJson([
                'success' => false,
                'output' => 'proc_open() ist auf diesem Server deaktiviert. Composer-Update kann nicht ausgeführt werden.',
                'timestamp' => date('Y-m-d H:i:s'),
            ]);
        }

        $composerBinary = $settings->composerPath && is_executable($settings->composerPath)
            ? $settings->composerPath
            : (new ExecutableFinder())->find('composer', null, $this->composerSearchDirs());

        if (!$composerBinary) {
            return $this->asJson([
                'success' => false,
                'output' => 'composer-Binary konnte nicht gefunden werden (weder im PATH noch an gängigen Standardorten).',
                'timestamp' => date('Y-m-d H:i:s'),
            ]);
        }

        try {
            $home = $this->resolveHome();
            $env = $home ? ['HOME' => $home, 'COMPOSER_HOME' => $home . '/.composer'] : null;

            $process = new Process(
                [$composerBinary, 'update', 'digitaldiff/diffbase', '--no-interaction'],
                CRAFT_BASE_PATH,
                $env,
                null,
                300
            );
            $process->run();
            $success = $process->isSuccessful();
            $output = $process->getOutput() . $process->getErrorOutput();
        } catch (Throwable $e) {
            $success = false;
            $output = 'Process-Ausführung fehlgeschlagen: ' . $e->getMessage();
        }

        return $this->asJson([
            'success' => $success,
            'output' => $output,
            'timestamp' => date('Y-m-d H:i:s')
        ]);
    }

    /**
     * Runs `php craft update all --backup --migrate --with-expired` and waits for it to finish.
     *
     * The caller (central monitoring) is expected to queue its requests, so the update runs
     * synchronously and the response carries the result.
     */
    public function actionCraftUpdate(): Response
    {
        Craft::$app->getResponse()->getHeaders()->set('Access-Control-Allow-Origin', 'https://smart.diff.ch');

        $plugin = Craft::$app->getPlugins()->getPlugin('diffbase');
        $settings = $plugin->getSettings();

        $providedKey = Craft::$app->getRequest()->getParam('key') ??
            Craft::$app->getRequest()->getHeaders()->get('X-API-Key');

        if (!$settings->apiKey || !is_string($providedKey) || !hash_equals($settings->apiKey, $providedKey)) {
            Craft::$app->getResponse()->setStatusCode(401);
            return $this->asJson(['error' => 'Invalid API key']);
        }

        if (!function_exists('proc_open')) {
            return $this->craftUpdateResponse(false, 'proc_open() ist auf diesem Server deaktiviert. Craft-Update kann nicht ausgeführt werden.');
        }

        // The update must survive a dropped connection (e.g. a monitoring timeout).
        ignore_user_abort(true);
        set_time_limit(0);

        $mutex = Craft::$app->getMutex();
        $lockName = 'diffbase-craft-update';

        if (!$mutex->acquire($lockName)) {
            Craft::$app->getResponse()->setStatusCode(409);
            return $this->asJson(['error' => 'An update is already running']);
        }

        try {
            // PHP_BINARY points to php-fpm/php-cgi under the web SAPI, so the CLI binary is looked up.
            $phpBinary = (new ExecutableFinder())->find('php', null, $this->composerSearchDirs());

            if (!$phpBinary) {
                return $this->craftUpdateResponse(false, 'php-Binary konnte nicht gefunden werden (weder im PATH noch an gängigen Standardorten).');
            }

            $home = $this->resolveHome();
            $env = $home ? ['HOME' => $home, 'COMPOSER_HOME' => $home . '/.composer'] : null;

            $process = new Process(
                [
                    $phpBinary,
                    '-d', 'memory_limit=-1',
                    CRAFT_BASE_PATH . '/craft',
                    'update', 'all',
                    '--backup', '--migrate', '--with-expired'
                ],
                CRAFT_BASE_PATH,
                $env,
                null,
                3600
            );
            $process->run();

            return $this->craftUpdateResponse(
                $process->isSuccessful(),
                $process->getOutput() . $process->getErrorOutput(),
                $process->getExitCode()
            );
        } catch (Throwable $e) {
            Craft::error('Craft update failed: ' . $e->getMessage(), __METHOD__);
            return $this->craftUpdateResponse(false, 'Process-Ausführung fehlgeschlagen: ' . $e->getMessage());
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Runs the installation's queue (`php craft queue/run`) and waits for it to finish.
     *
     * Meant to be called by the central monitoring, one installation after the other, instead of a
     * cron job on every installation: so only one queue runner is active on a server at a time.
     *
     * - Answers right away (`ran: false`) when there are no waiting jobs.
     * - Answers 409 when the queue is already running here (a reserved job, or another call).
     * - Stops the runner after `timeout` seconds (default 600, 60–3600). A job cut off this way
     *   stays reserved until its TTR expires and is then retried by the next run.
     */
    public function actionQueueRun(): Response
    {
        Craft::$app->getResponse()->getHeaders()->set('Access-Control-Allow-Origin', 'https://smart.diff.ch');

        $plugin = Craft::$app->getPlugins()->getPlugin('diffbase');
        $settings = $plugin->getSettings();
        $request = Craft::$app->getRequest();

        $providedKey = $request->getParam('key') ?? $request->getHeaders()->get('X-API-Key');

        if (!$settings->apiKey || !is_string($providedKey) || !hash_equals($settings->apiKey, $providedKey)) {
            Craft::$app->getResponse()->setStatusCode(401);
            return $this->asJson(['error' => 'Invalid API key']);
        }

        $queue = Craft::$app->getQueue();

        if (!$queue instanceof QueueInterface) {
            return $this->queueRunResponse(false, false, 'Die Queue dieser Installation unterstützt das Ausführen per Endpoint nicht (' . get_class($queue) . ').');
        }

        $before = $this->queueCounts($queue);

        if ($queue->getHasReservedJobs()) {
            Craft::$app->getResponse()->setStatusCode(409);
            return $this->asJson(['error' => 'The queue is already running', 'before' => $before]);
        }

        if (!$queue->getHasWaitingJobs()) {
            return $this->queueRunResponse(true, false, '', null, $before, $before);
        }

        if (!function_exists('proc_open')) {
            return $this->queueRunResponse(false, false, 'proc_open() ist auf diesem Server deaktiviert. Die Queue kann nicht ausgeführt werden.', null, $before);
        }

        $timeout = max(60, min(3600, (int)($request->getParam('timeout') ?? 600)));

        // Keep going if the monitoring drops the connection; the process timeout still applies
        ignore_user_abort(true);
        set_time_limit($timeout + 60);

        $mutex = Craft::$app->getMutex();
        $lockName = 'diffbase-queue-run';

        if (!$mutex->acquire($lockName)) {
            Craft::$app->getResponse()->setStatusCode(409);
            return $this->asJson(['error' => 'The queue is already running', 'before' => $before]);
        }

        try {
            // PHP_BINARY points to php-fpm/php-cgi under the web SAPI, so the CLI binary is looked up.
            $phpBinary = (new ExecutableFinder())->find('php', null, $this->composerSearchDirs());

            if (!$phpBinary) {
                return $this->queueRunResponse(false, false, 'php-Binary konnte nicht gefunden werden (weder im PATH noch an gängigen Standardorten).', null, $before);
            }

            $home = $this->resolveHome();
            $env = $home ? ['HOME' => $home] : null;

            $process = new Process(
                [$phpBinary, CRAFT_BASE_PATH . '/craft', 'queue/run', '--verbose'],
                CRAFT_BASE_PATH,
                $env,
                null,
                $timeout
            );

            $timedOut = false;
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                $timedOut = true;
            }

            $output = $process->getOutput() . $process->getErrorOutput();
            if ($timedOut) {
                $output .= "\nAbgebrochen nach {$timeout} s, die übrigen Jobs laufen beim nächsten Aufruf.";
                Craft::warning("Queue run stopped after {$timeout} seconds.", __METHOD__);
            }

            return $this->queueRunResponse(
                !$timedOut && $process->isSuccessful(),
                true,
                $output,
                $timedOut ? null : $process->getExitCode(),
                $before,
                $this->queueCounts($queue),
                $timedOut
            );
        } catch (Throwable $e) {
            Craft::error('Queue run failed: ' . $e->getMessage(), __METHOD__);
            return $this->queueRunResponse(false, true, 'Process-Ausführung fehlgeschlagen: ' . $e->getMessage(), null, $before);
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Returns the number of waiting, reserved and failed jobs, or only the total when the queue
     * doesn't break it down.
     *
     * @return array<string, int>
     */
    private function queueCounts(QueueInterface $queue): array
    {
        if ($queue instanceof Queue) {
            return [
                'waiting' => $queue->getTotalWaiting(),
                'reserved' => $queue->getTotalReserved(),
                'failed' => $queue->getTotalFailed(),
            ];
        }

        return ['total' => $queue->getTotalJobs()];
    }

    /**
     * Builds the JSON response of a queue run, with the output limited to its last 20 KB.
     */
    private function queueRunResponse(
        bool $success,
        bool $ran,
        string $output,
        ?int $exitCode = null,
        ?array $before = null,
        ?array $after = null,
        bool $timedOut = false,
    ): Response {
        if (!$success) {
            Craft::$app->getResponse()->setStatusCode(500);
        }

        return $this->asJson([
            'success' => $success,
            'ran' => $ran,
            'timed_out' => $timedOut,
            'exit_code' => $exitCode,
            'before' => $before,
            'after' => $after,
            'output' => mb_substr($output, -20000),
            'timestamp' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Builds the JSON response of the Craft update, with the output limited to its last 20 KB.
     */
    private function craftUpdateResponse(bool $success, string $output, ?int $exitCode = null): Response
    {
        if (!$success) {
            Craft::$app->getResponse()->setStatusCode(500);
        }

        return $this->asJson([
            'success' => $success,
            'exit_code' => $exitCode,
            'output' => mb_substr($output, -20000),
            'timestamp' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Resolves the home directory of the user running PHP.
     *
     * `getenv('HOME')` is unreliable under PHP-FPM (often empty even though the CLI/SSH
     * session for the same user has it set), so the home directory is resolved via
     * `posix_getpwuid()` instead, which reads it directly from the OS user database.
     */
    private function resolveHome(): ?string
    {
        $home = null;
        if (function_exists('posix_getpwuid') && function_exists('posix_getuid')) {
            $home = posix_getpwuid(posix_getuid())['dir'] ?? null;
        }
        return $home ?: (getenv('HOME') ?: null);
    }

    /**
     * Common locations for the composer binary on Managed-/Shared-Hosting.
     */
    private function composerSearchDirs(): array
    {
        $home = $this->resolveHome();

        $dirs = [
            '/usr/local/bin',
            '/usr/bin',
            '/opt/homebrew/bin',
            '/opt/cpanel/composer/bin', // cPanel Composer Manager
        ];

        if ($home) {
            $dirs[] = $home . '/bin'; // cyon und viele weitere Hoster
            $dirs[] = $home . '/.composer/vendor/bin';
            $dirs[] = $home . '/.local/bin';
        }

        return $dirs;
    }
}
